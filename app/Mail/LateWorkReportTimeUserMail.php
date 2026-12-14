<?php

namespace App\Mail;

use App\Models\LateWorkRequest;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class LateWorkReportTimeUserMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param array{key: string, label: string, policy: string} $report
     */
    public function __construct(
        public LateWorkRequest $lateWorkRequest,
        public array $report,
        public Carbon $reportingDate,
        public bool $isUpdate = false
    ) {
    }

    public function build()
    {
        $req = $this->lateWorkRequest;
        $attendance = $req->attendance_verification;
        $day = $this->reportingDate->format('D, d M Y');
        $isLeave = in_array($this->report['key'], ['half', 'full'], true);

        $inHours = LateWorkRequest::recoveryInHours();
        $recovery = LateWorkRequest::recoveryText($this->report, $inHours);

        $subject = ($this->isUpdate ? 'Updated: ' : '')
            . ($inHours ? "Late work recovery: {$recovery}" : ($isLeave ? "{$this->report['label']} on {$day}" : "Report to work by {$this->report['label']} on {$day}"))
            . " - {$req->reference_number}";

        return $this->from(
            env('LATE_WORK_MAIL_FROM_ADDRESS', config('mail.from.address')),
            env('LATE_WORK_MAIL_FROM_NAME', 'Loops HR - Late Work')
        )
            ->subject($subject)
            ->view('emails.late-work.report-time')
            ->with([
                'req' => $req,
                'staffName' => $req->user->name ?? 'Staff member',
                'day' => $day,
                'isLeave' => $isLeave,
                'inHours' => $inHours,
                'recovery' => $recovery,
                'leftEarly' => $attendance['verified'] === false,
                'clockIn' => $attendance['effective_in'],
                'clockOut' => $attendance['effective_out'],
                'viewUrl' => route('late-work.index', ['tab' => 'mine']),
            ]);
    }
}
