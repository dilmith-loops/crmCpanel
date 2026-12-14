<?php

namespace App\Services;

use App\Models\AttendanceLog;
use App\Models\LateWorkRequest;
use App\Services\Concerns\DispatchesSignedWebhook;
use Illuminate\Support\Facades\Log;

class LieuLeaveWebhookService
{
    use DispatchesSignedWebhook;

    /**
     * Get the configured Lieu Leave webhook URL.
     */
    public function getWebhookUrl(): ?string
    {
        return $this->resolveConfiguredValue(
            'services.lieu_leave.webhook_url',
            'LIEU_LEAVE_WEBHOOK_URL',
            'lieu_leave_webhook_url'
        );
    }

    /**
     * Get the configured Lieu Leave webhook secret for HMAC signing.
     */
    public function getWebhookSecret(): ?string
    {
        return $this->resolveConfiguredValue(
            'services.lieu_leave.webhook_secret',
            'LIEU_LEAVE_WEBHOOK_SECRET',
            'lieu_leave_webhook_secret'
        );
    }

    /**
     * Determine whether a LateWorkRequest qualifies to dispatch a lieu leave webhook.
     */
    public function isEligible(LateWorkRequest $lateWorkRequest): bool
    {
        return $lateWorkRequest->isWeekendOrHolidayWork()
            && !empty($lateWorkRequest->actual_lieu['code'])
            && $lateWorkRequest->status === 'approved';
    }

    /**
     * Build the structured JSON payload for calculated lieu leave entitlement.
     *
     * @return array<string, mixed>
     */
    public function buildPayload(LateWorkRequest $lateWorkRequest, string $event = 'lieu_leave.entitled'): array
    {
        $lateWorkRequest->loadMissing(['user', 'department', 'hod', 'decidedBy']);

        // Only test pings can get here before the actual hours are known.
        $counted = $lateWorkRequest->actual_lieu
            ?? ['code' => $lateWorkRequest->lieu, 'hours' => $lateWorkRequest->calculated_duration_hours, 'worked_hours' => null, 'source' => 'requested_hours'];
        $entitlement = new LateWorkRequest(['lieu' => $counted['code']]);
        $log = $lateWorkRequest->is_wfh ? null : $lateWorkRequest->matched_attendance_log;

        $isPublicHoliday = (bool) $lateWorkRequest->is_holiday;
        $isWeekend = $lateWorkRequest->date
            ? $lateWorkRequest->date->isWeekend()
            : ($lateWorkRequest->type === 'weekend' && !$isPublicHoliday);

        return [
            'event' => $event,
            'sent_at' => now()->toIso8601String(),
            'request_id' => $lateWorkRequest->id,
            'reference_number' => $lateWorkRequest->reference_number,
            'employee' => $this->employeePayload($lateWorkRequest),
            'work' => [
                'type' => $lateWorkRequest->type,
                'work_category' => $isPublicHoliday ? 'public_holiday' : 'weekend',
                'is_public_holiday' => $isPublicHoliday,
                'is_weekend' => $isWeekend,
                'is_wfh' => (bool) $lateWorkRequest->is_wfh,
                'date' => $lateWorkRequest->date?->toDateString(),
                'start_time' => $lateWorkRequest->start_time ? substr($lateWorkRequest->start_time, 0, 5) : null,
                'finish_time' => $lateWorkRequest->finish_time ? substr($lateWorkRequest->finish_time, 0, 5) : null,
                'actual_clock_in' => $log?->effective_clock_in,
                'actual_clock_out' => $this->clockOutForPayload($log),
                'duration_hours' => $counted['hours'],
                'worked_duration_hours' => $counted['worked_hours'],
                'duration_source' => $counted['source'],
                'requested_duration_hours' => $lateWorkRequest->calculated_duration_hours,
                'job_number' => $lateWorkRequest->job_number,
                'reason' => $lateWorkRequest->reason,
            ],
            'lieu_leave_count' => $entitlement->lieu_days,
            'lieu_leave' => [
                'code' => $entitlement->lieu,
                'days' => $entitlement->lieu_days,
                'label' => $entitlement->lieu_label,
                'entitled' => $entitlement->lieu_entitled_text,
            ],
            'approval' => $this->approvalPayload($lateWorkRequest),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function employeePayload(LateWorkRequest $lateWorkRequest): array
    {
        return [
            'id' => $lateWorkRequest->user?->id,
            'employee_number' => $lateWorkRequest->user?->employee_number,
            'name' => $lateWorkRequest->user?->name,
            'email' => $lateWorkRequest->user?->email,
            'department' => $lateWorkRequest->department_name
                ?: ($lateWorkRequest->department?->name ?? $lateWorkRequest->user?->department),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function approvalPayload(LateWorkRequest $lateWorkRequest): array
    {
        return [
            'status' => $lateWorkRequest->status,
            'approved_by' => $lateWorkRequest->decidedBy?->name,
            'approved_at' => $lateWorkRequest->decided_at?->toIso8601String(),
        ];
    }

    /**
     * Midnight is stored as "24:00" internally; send it as a normal clock time.
     */
    private function clockOutForPayload(?AttendanceLog $log): ?string
    {
        return $log?->effective_clock_out === '24:00' ? '00:00' : $log?->effective_clock_out;
    }

    /**
     * Build the late work recovery payload: who approved it and when to report to work,
     * calculated from the actual fingerprint clock-out.
     *
     * @param array{key: string, label: string, policy: string} $report
     * @return array<string, mixed>
     */
    public function buildRecoveryPayload(LateWorkRequest $lateWorkRequest, array $report, string $event = 'late_work.recovery'): array
    {
        $lateWorkRequest->loadMissing(['user', 'department', 'decidedBy']);
        $log = $lateWorkRequest->matched_attendance_log;

        return [
            'event' => $event,
            'sent_at' => now()->toIso8601String(),
            'request_id' => $lateWorkRequest->id,
            'reference_number' => $lateWorkRequest->reference_number,
            'employee' => $this->employeePayload($lateWorkRequest),
            'work' => [
                'type' => $lateWorkRequest->type,
                'date' => $lateWorkRequest->date->toDateString(),
                'requested_finish_time' => substr((string) $lateWorkRequest->finish_time, 0, 5),
                'actual_clock_in' => $log?->effective_clock_in,
                'actual_clock_out' => $this->clockOutForPayload($log),
                'job_number' => $lateWorkRequest->job_number,
                'reason' => $lateWorkRequest->reason,
            ],
            'late_work_recovery' => LateWorkRequest::recoveryInHours() ? [
                'format' => 'hours',
                'approved_by' => $lateWorkRequest->decidedBy?->name,
                'recovery_hours' => LateWorkRequest::recoveryHours()[$report['key']],
                'label' => LateWorkRequest::recoveryHoursLabel($report['key']),
                'policy' => $report['policy'],
            ] : [
                'format' => 'time',
                'approved_by' => $lateWorkRequest->decidedBy?->name,
                // Null when the recovery is a half or full day off rather than a later start.
                'time_to_report' => match ($report['key']) {
                    'normal' => '09:00',
                    '10am' => '10:00',
                    '11am' => '11:00',
                    default => null,
                },
                'reporting_date' => LateWorkReportTimeService::reportingDate($lateWorkRequest->date)->toDateString(),
                'code' => $report['key'],
                'label' => $report['label'],
                'policy' => $report['policy'],
            ],
            'approval' => $this->approvalPayload($lateWorkRequest),
        ];
    }

    /**
     * Send an approved weekday late work request to the HR webhook as a late work recovery.
     *
     * @return array<string, mixed>
     */
    public function sendRecovery(LateWorkRequest $lateWorkRequest, string $event = 'late_work.recovery', ?string $customUrl = null): array
    {
        $url = $customUrl ?: $this->getWebhookUrl();
        $report = $lateWorkRequest->actual_next_day_report;

        // A normal start is only sent to correct a recovery HR already has.
        $isRecovery = $report && ($report['key'] !== 'normal' || $event === 'late_work.recovery_updated');

        if (empty($url) || $lateWorkRequest->status !== 'approved' || !$isRecovery) {
            return [
                'success' => false,
                'status' => null,
                'message' => empty($url)
                    ? 'LIEU_LEAVE_WEBHOOK_URL is not configured.'
                    : 'Request is not approved weekday late work with fingerprints that earn a late start or time off.',
                'payload' => null,
            ];
        }

        return $this->postSignedWebhook(
            $url,
            $this->buildRecoveryPayload($lateWorkRequest, $report, $event),
            $event,
            $this->getWebhookSecret(),
            'LoopsCRM-LieuLeaveWebhook/1.0',
            'Late work recovery webhook',
            ['reference_number' => $lateWorkRequest->reference_number, 'recovery' => $report['key']]
        );
    }

    /**
     * Dispatch the lieu leave webhook for a qualifying LateWorkRequest.
     *
     * @return array<string, mixed>
     */
    public function send(LateWorkRequest $lateWorkRequest, string $event = 'lieu_leave.entitled', ?string $customUrl = null): array
    {
        $url = $customUrl ?: $this->getWebhookUrl();

        if (empty($url)) {
            Log::channel('single')->debug("Lieu leave webhook skipped for {$lateWorkRequest->reference_number}: LIEU_LEAVE_WEBHOOK_URL is not configured.");
            return [
                'success' => false,
                'status' => null,
                'message' => 'LIEU_LEAVE_WEBHOOK_URL is not configured.',
                'payload' => null,
            ];
        }

        // A correction may bring the entitlement down to zero.
        $isCorrection = $event === 'lieu_leave.updated' && $lateWorkRequest->status === 'approved' && $lateWorkRequest->actual_lieu;

        if (!$isCorrection && !$this->isEligible($lateWorkRequest)) {
            return [
                'success' => false,
                'status' => null,
                'message' => 'Request is not an approved weekend/public holiday shift with at least 4 fingerprint hours recorded.',
                'payload' => null,
            ];
        }

        $payload = $this->buildPayload($lateWorkRequest, $event);

        return $this->postSignedWebhook(
            $url,
            $payload,
            $event,
            $this->getWebhookSecret(),
            'LoopsCRM-LieuLeaveWebhook/1.0',
            'Lieu leave webhook',
            [
                'reference_number' => $lateWorkRequest->reference_number,
                'employee_number' => $payload['employee']['employee_number'] ?? null,
                'lieu' => $payload['lieu_leave']['code'] ?? null,
                'days' => $payload['lieu_leave']['days'] ?? null,
            ]
        );
    }

    /**
     * Send a test webhook using the latest eligible record, or a representative sample payload.
     *
     * @return array<string, mixed>
     */
    public function sendTest(?string $customUrl = null): array
    {
        $url = $customUrl ?: $this->getWebhookUrl();

        if (empty($url)) {
            return [
                'success' => false,
                'status' => null,
                'message' => 'No Lieu Leave webhook URL configured. Please set LIEU_LEAVE_WEBHOOK_URL in .env or settings.',
                'payload' => null,
            ];
        }

        $latestEligible = LateWorkRequest::with(['user', 'department', 'hod', 'decidedBy'])
            ->where('status', 'approved')
            ->where(function ($q) {
                $q->where('type', 'weekend')
                    ->orWhere('is_holiday', true);
            })
            ->whereNotNull('lieu')
            ->latest('id')
            ->first();

        if ($latestEligible) {
            $payload = $this->buildPayload($latestEligible, 'lieu_leave.test');
            $payload['test'] = true;

            return $this->postSignedWebhook(
                $url,
                $payload,
                'lieu_leave.test',
                $this->getWebhookSecret(),
                'LoopsCRM-LieuLeaveWebhook/1.0',
                'Lieu leave webhook (test)',
                ['reference_number' => $latestEligible->reference_number]
            );
        }

        $payload = [
            'event' => 'lieu_leave.test',
            'test' => true,
            'sent_at' => now()->toIso8601String(),
            'request_id' => null,
            'reference_number' => 'LW-SAMPLE-0001',
            'employee' => [
                'id' => null,
                'employee_number' => 'EMP-001',
                'name' => 'Sample Employee',
                'email' => 'employee@loopsintegrated.com',
                'department' => 'Tech',
            ],
            'work' => [
                'type' => 'weekend',
                'work_category' => 'weekend',
                'is_public_holiday' => false,
                'is_weekend' => true,
                'is_wfh' => false,
                'date' => now()->toDateString(),
                'start_time' => '09:00',
                'finish_time' => '18:00',
                'duration_hours' => 9.0,
                'job_number' => 'LOOPS/2026/0001',
                'reason' => 'Sample weekend deployment support',
            ],
            'lieu_leave_count' => 1.0,
            'lieu_leave' => [
                'code' => 'full',
                'days' => 1.0,
                'label' => 'Full day (1.0)',
                'entitled' => 'Entitled: Full Day Leave (1.0 day)',
            ],
            'approval' => [
                'status' => 'approved',
                'approved_by' => 'Sample HOD',
                'approved_at' => now()->toIso8601String(),
            ],
        ];

        return $this->postSignedWebhook(
            $url,
            $payload,
            'lieu_leave.test',
            $this->getWebhookSecret(),
            'LoopsCRM-LieuLeaveWebhook/1.0',
            'Lieu leave webhook (test)'
        );
    }
}
