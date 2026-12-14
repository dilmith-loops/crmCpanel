<?php

namespace App\Console\Commands;

use App\Models\LateWorkRequest;
use App\Services\LieuLeaveWebhookService;
use Illuminate\Console\Command;

class SendLieuLeaveWebhookCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'webhook:lieu-leave-test
                            {--request= : LateWorkRequest ID or Reference Number (e.g. LW-2026-0001)}
                            {--url= : Custom webhook URL to test}';

    /**
     * @var string
     */
    protected $description = 'Test or trigger the Lieu Leave webhook for an approved request (weekday late work is sent as a late work recovery)';

    /**
     * Execute the console command.
     */
    public function handle(LieuLeaveWebhookService $webhookService): int
    {
        $customUrl = $this->option('url');
        $requestOpt = $this->option('request');

        $activeUrl = $customUrl ?: $webhookService->getWebhookUrl();
        $this->info('=== Lieu Leave Webhook Dispatcher ===');
        $this->line('Target URL: ' . ($activeUrl ?: '<NOT CONFIGURED>'));
        $this->line('Secret:     ' . ($webhookService->getWebhookSecret() ? '<CONFIGURED (HMAC-SHA256)>' : '<NONE>'));

        if (empty($activeUrl)) {
            $this->error('No webhook URL configured! Set LIEU_LEAVE_WEBHOOK_URL in .env or pass --url=https://...');
            return Command::FAILURE;
        }

        if ($requestOpt) {
            $lateWork = LateWorkRequest::with(['user', 'department', 'hod', 'decidedBy'])
                ->where(function ($q) use ($requestOpt) {
                    if (is_numeric($requestOpt)) {
                        $q->where('id', (int) $requestOpt);
                    }
                    $q->orWhere('reference_number', $requestOpt);
                })
                ->first();

            if (!$lateWork) {
                $this->error("LateWorkRequest not found for '{$requestOpt}'.");
                return Command::FAILURE;
            }

            $result = $webhookService->isEligible($lateWork)
                ? $webhookService->send($lateWork, 'lieu_leave.entitled', $activeUrl)
                : $webhookService->sendRecovery($lateWork, 'late_work.recovery', $activeUrl);
        } else {
            $result = $webhookService->sendTest($activeUrl);
        }

        $this->line('Payload:    ' . json_encode($result['payload'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        if ($result['success']) {
            $this->info('SUCCESS: ' . $result['message']);
            return Command::SUCCESS;
        }

        $this->error('FAILED: ' . $result['message']);
        return Command::FAILURE;
    }
}
