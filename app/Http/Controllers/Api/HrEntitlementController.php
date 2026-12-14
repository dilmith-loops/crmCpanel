<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AttendanceLog;
use App\Models\LateWorkCancellation;
use App\Models\LateWorkRequest;
use App\Services\LateWorkReportTimeService;
use App\Services\LieuLeaveWebhookService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;

class HrEntitlementController extends Controller
{
    private const MAX_DAYS = 31;

    /**
     * Current late work recoveries and lieu leave for a range of work dates, in the same
     * formats as the HR webhook. Only finished shifts are listed.
     */
    public function index(Request $request, LieuLeaveWebhookService $webhook): JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d',
            'type' => 'nullable|in:late_work_recovery,lieu_leave',
            'employee_number' => 'nullable|string|max:64',
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->first());
        }

        $to = Carbon::parse($request->query('to') ?: today())->startOfDay();
        $from = $request->query('from')
            ? Carbon::parse($request->query('from'))->startOfDay()
            : $to->copy()->subDays(self::MAX_DAYS - 1);
        if ($from->gt($to) || $from->diffInDays($to) >= self::MAX_DAYS) {
            return $this->invalid('"from" must not be after "to", and the range can cover at most ' . self::MAX_DAYS . ' days.');
        }

        $requests = $this->finishedRequests($from, $to, $request->query('employee_number'));
        $type = $request->query('type');
        $data = ['late_work_recoveries' => [], 'lieu_leaves' => [], 'cancelled' => []];

        if ($type !== 'lieu_leave') {
            $data['late_work_recoveries'] = $this->oncePerDay(
                $requests->filter(fn ($r) => ($r->actual_next_day_report['key'] ?? 'normal') !== 'normal'),
                'recovery_webhook_key'
            )->map(fn ($r) => $webhook->buildRecoveryPayload($r, $r->actual_next_day_report))->all();
        }

        if ($type !== 'late_work_recovery') {
            $data['lieu_leaves'] = $this->oncePerDay(
                $requests->filter(fn ($r) => $webhook->isEligible($r)),
                'lieu_webhook_key'
            )->map(fn ($r) => $webhook->buildPayload($r))->all();
        }

        $data['cancelled'] = $this->cancellations($from, $to, $type, $request->query('employee_number'));

        return response()->json([
            'success' => true,
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'data' => $data,
        ]);
    }

    /**
     * @return Collection<int, LateWorkRequest>
     */
    private function finishedRequests(Carbon $from, Carbon $to, ?string $employeeNumber): Collection
    {
        $requests = LateWorkRequest::with(['user', 'department', 'decidedBy'])
            ->where('status', 'approved')
            ->whereDate('date', '>=', $from->toDateString())
            ->whereDate('date', '<=', $to->toDateString())
            ->orderBy('date')
            ->orderBy('id')
            ->get()
            ->filter(fn ($r) => now()->gte(LateWorkReportTimeService::shiftOver($r)));

        if ($employeeNumber !== null && $employeeNumber !== '') {
            $wanted = AttendanceLog::normalizeAttendanceUserId($employeeNumber);
            $requests = $requests->filter(fn ($r) => AttendanceLog::normalizeAttendanceUserId($r->user?->employee_number) === $wanted);
        }

        $logs = AttendanceLog::mapForRequests($requests);

        return $requests->each(fn ($r) => $r->setAttendanceLog($logs[$r->id] ?? null))->values();
    }

    /**
     * Approved requests since deleted or un-approved. Matches the work date or the date of the
     * cancellation, so HR still hears about old shifts cancelled recently.
     *
     * @return array<int, array<string, mixed>>
     */
    private function cancellations(Carbon $from, Carbon $to, ?string $type, ?string $employeeNumber): array
    {
        $range = [$from->toDateString() . ' 00:00:00', $to->toDateString() . ' 23:59:59'];
        $wanted = AttendanceLog::normalizeAttendanceUserId($employeeNumber);

        return LateWorkCancellation::where(fn ($q) => $q->whereBetween('work_date', $range)->orWhereBetween('cancelled_at', $range))
            ->when($type, fn ($q) => $q->where('record_type', $type))
            ->orderBy('cancelled_at')
            ->orderBy('id')
            ->get()
            ->filter(fn ($c) => $wanted === '' || AttendanceLog::normalizeAttendanceUserId($c->employee_number) === $wanted)
            ->map(fn ($c) => $c->toPayload())
            ->values()
            ->all();
    }

    /**
     * Requests sharing one day's fingerprints earn one entitlement. Keep the reference the
     * webhook already used, if any, so both channels agree.
     */
    private function oncePerDay(Collection $requests, string $webhookKey): Collection
    {
        return $requests
            ->sortBy(fn ($r) => $r->{$webhookKey} ? 0 : 1)
            ->unique(fn ($r) => $r->is_wfh ? "request-{$r->id}" : $r->user_id . '|' . $r->date->toDateString())
            ->sortBy('id')
            ->values();
    }

    private function invalid(string $message): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message], 422);
    }
}
