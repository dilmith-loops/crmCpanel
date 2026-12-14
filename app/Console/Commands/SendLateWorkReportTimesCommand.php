<?php

namespace App\Console\Commands;

use App\Services\LateWorkReportTimeService;
use Illuminate\Console\Command;

class SendLateWorkReportTimesCommand extends Command
{
    protected $signature = 'late-work:send-report-times';

    protected $description = 'Email next-day reporting times still owed to staff with approved late work';

    public function handle(LateWorkReportTimeService $service): int
    {
        $sent = $service->processDates($service->pendingDates());
        $this->info("Sent {$sent} reporting time email(s).");

        return self::SUCCESS;
    }
}
