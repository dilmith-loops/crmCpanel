<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

use Illuminate\Support\Facades\Schedule;

Schedule::command('invoices:check-pending')->daily();
Schedule::command('petty-cash:send-iou-reminders')->daily();
Schedule::command('late-work:send-report-times')->dailyAt('06:05');
Schedule::command('hr:sync-holidays')->hourly()->withoutOverlapping();
