<?php

namespace App\Services;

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
            && !empty($lateWorkRequest->lieu)
            && $lateWorkRequest->lieu_days > 0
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

        $isPublicHoliday = (bool) $lateWorkRequest->is_holiday;
        $isWeekend = $lateWorkRequest->date
            ? $lateWorkRequest->date->isWeekend()
            : ($lateWorkRequest->type === 'weekend' && !$isPublicHoliday);

        return [
            'event' => $event,
            'sent_at' => now()->toIso8601String(),
            'request_id' => $lateWorkRequest->id,
            'reference_number' => $lateWorkRequest->reference_number,
            'employee' => [
                'id' => $lateWorkRequest->user?->id,
                'employee_number' => $lateWorkRequest->user?->employee_number,
                'name' => $lateWorkRequest->user?->name,
                'email' => $lateWorkRequest->user?->email,
                'department' => $lateWorkRequest->department_name
                    ?: ($lateWorkRequest->department?->name ?? $lateWorkRequest->user?->department),
            ],
            'work' => [
                'type' => $lateWorkRequest->type,
                'work_category' => $isPublicHoliday ? 'public_holiday' : 'weekend',
                'is_public_holiday' => $isPublicHoliday,
                'is_weekend' => $isWeekend,
                'is_wfh' => (bool) $lateWorkRequest->is_wfh,
                'date' => $lateWorkRequest->date?->toDateString(),
                'start_time' => $lateWorkRequest->start_time ? substr($lateWorkRequest->start_time, 0, 5) : null,
                'finish_time' => $lateWorkRequest->finish_time ? substr($lateWorkRequest->finish_time, 0, 5) : null,
                'duration_hours' => $lateWorkRequest->calculated_duration_hours,
                'job_number' => $lateWorkRequest->job_number,
                'reason' => $lateWorkRequest->reason,
            ],
            'lieu_leave' => [
                'code' => $lateWorkRequest->lieu,
                'days' => $lateWorkRequest->lieu_days,
                'label' => $lateWorkRequest->lieu_label,
                'entitled' => $lateWorkRequest->lieu_entitled_text,
            ],
            'approval' => [
                'status' => $lateWorkRequest->status,
                'approved_by' => $lateWorkRequest->decidedBy?->name,
                'approved_at' => $lateWorkRequest->decided_at?->toIso8601String(),
            ],
        ];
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

        if (!$this->isEligible($lateWorkRequest)) {
            return [
                'success' => false,
                'status' => null,
                'message' => 'Request is not an approved weekend/public holiday shift with lieu leave entitlement.',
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
