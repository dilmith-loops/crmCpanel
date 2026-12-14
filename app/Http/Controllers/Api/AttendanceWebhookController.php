<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AttendanceLog;
use App\Services\LateWorkReportTimeService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class AttendanceWebhookController extends Controller
{
    /**
     * Health-check endpoint for the attendance webhook.
     */
    public function status(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'Attendance webhook endpoint is active.',
        ]);
    }

    /**
     * Receive and store punch records from the attendance system webhook.
     */
    public function handle(Request $request): JsonResponse
    {
        $configuredSecret = config('services.attendance.webhook_secret') ?: env('ATTENDANCE_WEBHOOK_SECRET');
        if (!empty($configuredSecret)) {
            $providedSecret = $request->header('X-Webhook-Secret')
                ?? $request->header('X-Webhook-Token')
                ?? $request->bearerToken();

            if (!hash_equals((string) $configuredSecret, (string) $providedSecret)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized webhook request.',
                ], 401);
            }
        }

        $payload = $request->all();
        $event = $payload['event'] ?? null;
        $webhookId = isset($payload['webhook_id']) ? (int) $payload['webhook_id'] : null;

        $sentAt = null;
        if (!empty($payload['sent_at'])) {
            try {
                $sentAt = Carbon::parse($payload['sent_at']);
            } catch (\Throwable $e) {
                $sentAt = null;
            }
        }

        // Accept standard payload {"data": [...]} as well as single-record object in data or root.
        $records = [];
        if (isset($payload['data'])) {
            if (is_array($payload['data'])) {
                $records = array_is_list($payload['data']) ? $payload['data'] : [$payload['data']];
            }
        } elseif (isset($payload['punch']) && is_array($payload['punch'])) {
            $records = [$payload['punch']];
        } elseif (isset($payload['user_id']) || isset($payload['employee_id'])) {
            $records = [$payload];
        }

        $processed = 0;
        $skipped = 0;
        $matchedUsers = 0;
        $workDates = [];

        foreach ($records as $row) {
            if (!is_array($row)) {
                $skipped++;
                continue;
            }

            $log = AttendanceLog::upsertFromWebhookRow($row, $event, $webhookId, $sentAt);
            if (!$log) {
                $skipped++;
                continue;
            }

            if ($log->crm_user_id) {
                $matchedUsers++;
            }
            $workDates[] = (string) $log->attendance_date;

            $processed++;
        }

        // Email reporting times for these punches, plus any earlier night still waiting to be sent
        $reportTimes = app(LateWorkReportTimeService::class);
        $reportTimes->processDates([...$workDates, ...$reportTimes->pendingDates()]);

        Log::info('Attendance webhook processed', [
            'event' => $event,
            'webhook_id' => $webhookId,
            'processed' => $processed,
            'skipped' => $skipped,
            'matched_users' => $matchedUsers,
        ]);

        return response()->json([
            'success' => true,
            'event' => $event,
            'processed' => $processed,
            'skipped' => $skipped,
            'matched_users' => $matchedUsers,
        ]);
    }
}
