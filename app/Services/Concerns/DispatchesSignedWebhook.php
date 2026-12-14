<?php

namespace App\Services\Concerns;

use App\Models\Setting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

trait DispatchesSignedWebhook
{
    /**
     * Resolve a webhook setting from Laravel config/env first, then Settings DB.
     */
    protected function resolveConfiguredValue(string $configKey, string $envKey, string $settingKey): ?string
    {
        $value = config($configKey) ?: env($envKey);

        if (empty($value) && class_exists(Setting::class)) {
            $value = Setting::get($settingKey);
        }

        return !empty($value) ? trim((string) $value) : null;
    }

    /**
     * Dispatch a signed JSON HTTP POST webhook request.
     *
     * @param  array<string, mixed>  $logContext
     * @return array<string, mixed>
     */
    protected function postSignedWebhook(
        string $url,
        array $payload,
        string $event,
        ?string $secret,
        string $userAgent,
        string $label,
        array $logContext = []
    ): array {
        $jsonBody = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $headers = [
            'Accept' => 'application/json',
            'User-Agent' => $userAgent,
            'X-Webhook-Event' => $event,
        ];

        if (!empty($secret)) {
            $headers['X-Webhook-Signature'] = hash_hmac('sha256', (string) $jsonBody, $secret);
            $headers['X-Webhook-Token'] = $secret;
        }

        try {
            $response = Http::withHeaders($headers)
                ->timeout(5)
                // Send the exact bytes that were signed; re-encoding would break the signature
                ->withBody((string) $jsonBody, 'application/json')
                ->post($url);

            $success = $response->successful();
            $status = $response->status();
            $body = substr($response->body(), 0, 500);

            if ($success) {
                Log::channel('single')->info("{$label} delivered successfully to {$url} [Status: {$status}]", array_merge([
                    'event' => $event,
                ], $logContext));
            } else {
                Log::channel('single')->warning("{$label} failed to {$url} [Status: {$status}]", array_merge([
                    'event' => $event,
                    'response' => $body,
                ], $logContext));
            }

            return [
                'success' => $success,
                'status' => $status,
                'message' => $success ? "Delivered successfully (HTTP {$status})." : "Webhook server returned HTTP {$status}.",
                'response' => $body,
                'payload' => $payload,
            ];
        } catch (\Throwable $e) {
            Log::channel('single')->error("{$label} exception to {$url}: " . $e->getMessage(), array_merge([
                'event' => $event,
            ], $logContext));

            return [
                'success' => false,
                'status' => null,
                'message' => 'Connection error: ' . $e->getMessage(),
                'response' => null,
                'payload' => $payload,
            ];
        }
    }
}
