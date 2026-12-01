<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AttendanceLog;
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
        } elseif (isset($payload['user_id'])) {
            $records = [$payload];
        }

        $processed = 0;
        $skipped = 0;
        $matchedUsers = 0;

        foreach ($records as $row) {
            if (!is_array($row)) {
                $skipped++;
                continue;
            }

            $attendanceUserId = trim((string) ($row['user_id'] ?? ''));
            $parsedDate = AttendanceLog::parseWebhookDate($row['date'] ?? null);

            if ($attendanceUserId === '' || !$parsedDate) {
                $skipped++;
                continue;
            }

            $employeeName = isset($row['employee_name']) ? trim((string) $row['employee_name']) : null;
            $crmUser = AttendanceLog::resolveCrmUser($attendanceUserId, $employeeName);
            if ($crmUser) {
                $matchedUsers++;
            }

            $dateYmd = $parsedDate->format('Y-m-d');
            $attributes = [
                'crm_user_id' => $crmUser?->id,
                'employee_name' => $employeeName,
                'attendance_date' => $dateYmd,
                'day_type' => isset($row['day']) ? trim((string) $row['day']) : null,
                'pr_ab' => isset($row['pr_ab']) ? trim((string) $row['pr_ab']) : null,
                'clock_in' => isset($row['in']) ? trim((string) $row['in']) : null,
                'clock_out' => isset($row['out']) ? trim((string) $row['out']) : null,
                'clock_in_2' => isset($row['in_2']) ? trim((string) $row['in_2']) : null,
                'clock_out_2' => isset($row['out_2']) ? trim((string) $row['out_2']) : null,
                'late_duration' => isset($row['late']) ? trim((string) $row['late']) : null,
                'event' => $event,
                'webhook_id' => $webhookId,
                'sent_at' => $sentAt,
                'raw_payload' => $row,
            ];

            $existing = AttendanceLog::where('attendance_user_id', $attendanceUserId)
                ->whereDate('attendance_date', $dateYmd)
                ->first();

            if ($existing) {
                $existing->update($attributes);
            } else {
                AttendanceLog::create(array_merge([
                    'attendance_user_id' => $attendanceUserId,
                ], $attributes));
            }

            $processed++;
        }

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
