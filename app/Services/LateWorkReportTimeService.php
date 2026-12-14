<?php

namespace App\Services;

use App\Models\AttendanceLog;
use App\Models\Holiday;
use App\Models\LateWorkRequest;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Delivers what approved late work earns, calculated from the actual fingerprint punches:
 * - weekday late work: next-day reporting time, by email to staff and to the HR webhook;
 * - weekend and holiday work: lieu leave, to the HR webhook.
 */
class LateWorkReportTimeService
{
    private const WEBHOOK_BACKOFF_KEY = 'late_work_recovery_webhook_backoff';

    /** How long after the shift (or its approval) lieu leave is still sent or corrected. */
    private const LIEU_WINDOW_DAYS = 14;

    public function __construct(private LieuLeaveWebhookService $webhook)
    {
    }

    /**
     * Process approved requests for the given work dates (Y-m-d). Never throws, so
     * attendance ingestion cannot fail because of a notification problem.
     *
     * @param iterable<string> $dates
     */
    public function processDates(iterable $dates): int
    {
        $sent = 0;

        try {
            $dates = collect($dates)->map(fn ($d) => substr((string) $d, 0, 10))->unique();

            foreach ($dates as $date) {
                // Requests HR already knows about go first, so a correction keeps its reference.
                $requests = LateWorkRequest::with('user')
                    ->where('status', 'approved')
                    ->whereDate('date', $date)
                    ->orderBy('id')
                    ->get()
                    ->filter(fn ($r) => $r->type === 'late' || $r->isWeekendOrHolidayWork())
                    ->filter(fn ($r) => $this->isStillRelevant($r->date) || $this->isLieuStillRelevant($r))
                    ->sortBy(fn ($r) => $r->lieu_webhook_key || $r->recovery_webhook_key ? 0 : 1);

                $logs = AttendanceLog::mapForRequests($requests);
                foreach ($requests as $request) {
                    $request->setAttendanceLog($logs[$request->id] ?? null);
                    $sent += $this->process($request) ? 1 : 0;
                }
            }
        } catch (\Throwable $e) {
            Log::error('LateWorkReportTimeService::processDates failed: ' . $e->getMessage());
        }

        return $sent;
    }

    /**
     * Recent nights with approved late work still waiting for an email or recovery webhook.
     *
     * @return array<int, string>
     */
    public function pendingDates(): array
    {
        $hasWebhook = (bool) $this->webhook->getWebhookUrl();

        return LateWorkRequest::where('status', 'approved')
            ->where(function ($q) use ($hasWebhook) {
                $q->where(function ($late) use ($hasWebhook) {
                    $late->where('type', 'late')->where(function ($due) use ($hasWebhook) {
                        $due->whereNull('report_notified_key');
                        if ($hasWebhook) {
                            $due->orWhereNull('recovery_webhook_key');
                        }
                    });
                });
                if ($hasWebhook) {
                    // Not just unsent ones: a 'half' sent at lunch may have become a full day.
                    $q->orWhere('type', 'weekend')->orWhere('is_holiday', true);
                }
            })
            ->whereDate('date', '<', today())
            ->whereDate('date', '>=', today()->subDays(self::LIEU_WINDOW_DAYS))
            ->pluck('date')
            ->map(fn ($d) => $d->format('Y-m-d'))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Deliver everything due for one approved request.
     *
     * @return bool whether an email was sent
     */
    public function process(LateWorkRequest $request): bool
    {
        $this->processLieuLeave($request);

        return $this->processReportTime($request);
    }

    /**
     * Send lieu leave to the HR webhook once the actual fingerprint hours are final.
     */
    private function processLieuLeave(LateWorkRequest $request): void
    {
        $actual = $request->actual_lieu;
        if ($request->status !== 'approved' || !$actual || !$this->isLieuStillRelevant($request)) {
            return;
        }

        // Out before the requested finish may only be a break: wait until the day is over.
        if (!$request->is_wfh && !$request->attendance_verification['verified'] && now()->lt(self::shiftOver($request))) {
            return;
        }

        $key = $actual['code'] ?? 'none';
        if ($key === 'none' && !$request->lieu_webhook_key) {
            return; // Under 4 hours earns nothing, and HR was never told otherwise
        }

        $this->deliverWebhook($request, $key, 'lieu_webhook', fn (bool $isUpdate) =>
            $this->webhook->send($request, $isUpdate ? 'lieu_leave.updated' : 'lieu_leave.entitled'));
    }

    /**
     * When a shift's punches are final: 6 AM the next morning.
     */
    public static function shiftOver(LateWorkRequest $request): Carbon
    {
        return $request->date->copy()->startOfDay()->addDay()->setHour(AttendanceLog::OVERNIGHT_CUTOFF_HOUR);
    }

    private function isLieuStillRelevant(LateWorkRequest $request): bool
    {
        $cutoff = now()->subDays(self::LIEU_WINDOW_DAYS)->startOfDay();

        return $request->isWeekendOrHolidayWork()
            && ($request->date->gte($cutoff) || $request->decided_at?->gte($cutoff));
    }

    /**
     * Email staff and notify the HR webhook if the reporting time is final and not yet
     * delivered. Each is tracked separately, so one failing never repeats the other.
     *
     * @return bool whether an email was sent
     */
    private function processReportTime(LateWorkRequest $request): bool
    {
        $report = $request->actual_next_day_report;
        if ($request->status !== 'approved' || !$report || !$request->date || !$this->isStillRelevant($request->date)) {
            return false;
        }

        // Leaving early before 9 PM may only be a dinner break: wait until the night is over.
        if ($report['key'] === 'normal' && !$request->attendance_verification['verified'] && now()->lt(self::shiftOver($request))) {
            return false;
        }

        $reportingDate = self::reportingDate($request->date);

        // In hours mode a normal start earns nothing, so only email it to correct an earlier one.
        $nothingToSay = $report['key'] === 'normal' && !$request->report_notified_key && LateWorkRequest::recoveryInHours();

        $emailed = !$nothingToSay && $this->deliverOnce($request, $report['key'], 'report_notified', fn (bool $isUpdate) =>
            LateWorkMailService::sendReportTimeEmail($request, $report, $reportingDate, $isUpdate));

        // A normal 9:00 AM start is not a recovery; HR only hears of it to cancel one already sent.
        if ($report['key'] === 'normal' && !$request->recovery_webhook_key) {
            return $emailed;
        }

        $this->deliverWebhook($request, $report['key'], 'recovery_webhook', fn (bool $isUpdate) =>
            $this->webhook->sendRecovery($request, $isUpdate ? 'late_work.recovery_updated' : 'late_work.recovery'));

        return $emailed;
    }

    /**
     * @param callable(bool $isUpdate): array<string, mixed> $send
     */
    private function deliverWebhook(LateWorkRequest $request, string $key, string $prefix, callable $send): void
    {
        if (!$this->webhook->getWebhookUrl() || Cache::has(self::WEBHOOK_BACKOFF_KEY)) {
            return;
        }

        $this->deliverOnce($request, $key, $prefix, function (bool $isUpdate) use ($send) {
            $success = $send($isUpdate)['success'];
            if (!$success) {
                // An unreachable HR system must not slow down every fingerprint punch.
                Cache::put(self::WEBHOOK_BACKOFF_KEY, true, now()->addMinutes(5));
            }
            return $success;
        });
    }

    /**
     * Run a delivery once per policy bracket, recorded in "{$prefix}_key" / "{$prefix}_at".
     *
     * @param callable(bool $isUpdate): bool $deliver
     */
    private function deliverOnce(LateWorkRequest $request, string $key, string $prefix, callable $deliver): bool
    {
        $keyColumn = "{$prefix}_key";
        $atColumn = "{$prefix}_at";
        $previousKey = $request->{$keyColumn};
        $previousAt = $request->{$atColumn};
        if ($previousKey === $key) {
            return false;
        }

        // Several requests for one day share the same punches: deliver only once. Work from
        // home has no punches, so each of those requests stands on its own.
        $alreadyDelivered = !$request->is_wfh && LateWorkRequest::where('user_id', $request->user_id)
            ->whereKeyNot($request->id)
            ->where('status', 'approved')
            ->where('is_wfh', false)
            ->whereDate('date', $request->date->format('Y-m-d'))
            ->where($keyColumn, $key)
            ->exists();

        // Claim atomically so concurrent or retried webhooks cannot send duplicates.
        $claimed = LateWorkRequest::whereKey($request->id)
            ->where('status', 'approved')
            ->where(fn ($q) => $q->whereNull($keyColumn)->orWhere($keyColumn, '!=', $key))
            ->update([$keyColumn => $key, $atColumn => now()]);

        if (!$claimed || $alreadyDelivered) {
            return false;
        }

        $delivered = $deliver($previousKey !== null);
        if (!$delivered) {
            // Release the claim so the next punch or refetch retries.
            LateWorkRequest::whereKey($request->id)
                ->update([$keyColumn => $previousKey, $atColumn => $previousAt]);
        }

        return $delivered;
    }

    /**
     * Next working day after the late night, skipping weekends and configured holidays.
     */
    public static function reportingDate(Carbon $workDate): Carbon
    {
        $date = $workDate->copy()->startOfDay();
        do {
            $date->addDay();
        } while ($date->isWeekend() || Holiday::whereDate('date', $date->format('Y-m-d'))->exists());

        return $date;
    }

    /**
     * Refetching old months must not email staff about days that have already passed.
     */
    protected function isStillRelevant(Carbon $workDate): bool
    {
        return now()->lte(self::reportingDate($workDate)->endOfDay());
    }
}
