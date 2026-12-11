<?php

namespace App\Services;

use App\Models\Deal;
use App\Services\Concerns\DispatchesSignedWebhook;
use Illuminate\Support\Facades\Log;

class WorkflowWebhookService
{
    use DispatchesSignedWebhook;

    /**
     * Get the configured webhook URL.
     */
    public function getWebhookUrl(): ?string
    {
        return $this->resolveConfiguredValue('services.workflow.webhook_url', 'WORKFLOW_WEBHOOK_URL', 'workflow_webhook_url');
    }

    /**
     * Get the configured webhook secret for HMAC signing.
     */
    public function getWebhookSecret(): ?string
    {
        return $this->resolveConfiguredValue('services.workflow.webhook_secret', 'WORKFLOW_WEBHOOK_SECRET', 'workflow_webhook_secret');
    }

    /**
     * Resolve the brand name associated with a deal.
     * Looks first at the deal's estimates, then falls back to the customer's brand.
     */
    public function getBrandName(Deal $deal): ?string
    {
        // 1. Check associated estimates for a non-empty brand_name
        if ($deal->relationLoaded('estimates')) {
            $estimate = $deal->estimates
                ->filter(fn($e) => !empty(trim((string)$e->brand_name)))
                ->sortByDesc('id')
                ->first();
        } else {
            $estimate = $deal->estimates()
                ->whereNotNull('brand_name')
                ->where('brand_name', '!=', '')
                ->latest('id')
                ->first();
        }

        if ($estimate && !empty(trim((string)$estimate->brand_name))) {
            return trim((string)$estimate->brand_name);
        }

        // 2. Fallback to Customer brand
        if ($deal->relationLoaded('customer')) {
            $customerBrand = $deal->customer?->brand;
        } else {
            $customerBrand = $deal->customer()->value('brand');
        }

        if (!empty(trim((string)$customerBrand))) {
            return trim((string)$customerBrand);
        }

        // 3. Fallback to customer name or deal title
        $fallback = $deal->customer_name ?? ($deal->relationLoaded('customer') ? $deal->customer?->name : $deal->customer()->value('name')) ?? $deal->title ?? 'N/A';
        return trim((string)$fallback);
    }

    /**
     * Build the structured JSON payload for a deal.
     * Strictly contains only the job number and brand name as requested.
     */
    public function buildPayload(Deal $deal): array
    {
        return [
            'job_number' => $deal->job_number,
            'brand_name' => $this->getBrandName($deal),
        ];
    }

    /**
     * Send a webhook for a given deal.
     */
    public function send(Deal $deal, string $event = 'job.created'): array
    {
        $url = $this->getWebhookUrl();

        if (empty($url)) {
            Log::channel('single')->debug("Workflow webhook skipped for Deal #{$deal->id}: WORKFLOW_WEBHOOK_URL is not configured.");
            return [
                'success' => false,
                'message' => 'WORKFLOW_WEBHOOK_URL is not configured.',
                'status' => null,
                'payload' => null,
            ];
        }

        $payload = $this->buildPayload($deal);
        return $this->sendPayload($url, $payload, $event);
    }

    /**
     * Send a real webhook ping using the latest actual deal in the database.
     */
    public function sendTest(?string $customUrl = null): array
    {
        $url = $customUrl ?: $this->getWebhookUrl();

        if (empty($url)) {
            return [
                'success' => false,
                'message' => 'No webhook URL configured. Please set WORKFLOW_WEBHOOK_URL in .env or settings.',
                'status' => null,
                'payload' => null,
            ];
        }

        // Pick the latest actual job from the database (no fake test data)
        $deal = Deal::whereNotNull('job_number')
            ->where('job_number', '!=', '')
            ->with(['estimates', 'customer'])
            ->latest('id')
            ->first();

        if (!$deal) {
            return [
                'success' => false,
                'message' => 'No actual jobs found in the database to send.',
                'status' => null,
                'payload' => null,
            ];
        }

        $payload = $this->buildPayload($deal);
        return $this->sendPayload($url, $payload, 'job.updated');
    }

    /**
     * Dispatch HTTP POST request with headers, timeout, and signature.
     */
    protected function sendPayload(string $url, array $payload, string $event): array
    {
        return $this->postSignedWebhook(
            $url,
            $payload,
            $event,
            $this->getWebhookSecret(),
            'LoopsCRM-WorkflowWebhook/1.0',
            'Workflow webhook',
            [
                'job_number' => $payload['job_number'] ?? null,
                'brand_name' => $payload['brand_name'] ?? null,
            ]
        );
    }
}
