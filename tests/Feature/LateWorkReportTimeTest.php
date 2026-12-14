<?php

namespace Tests\Feature;

use App\Mail\LateWorkReportTimeUserMail;
use App\Models\AttendanceLog;
use App\Models\Department;
use App\Models\Holiday;
use App\Models\LateWorkRequest;
use App\Models\Setting;
use App\Models\User;
use App\Services\AttHubService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LateWorkReportTimeTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;
    private User $hod;
    private Department $dept;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::preventStrayRequests();
        Carbon::setTestNow('2026-12-09 08:00:00'); // the morning after Tue 8 Dec

        $this->dept = Department::firstOrCreate(['name' => 'Tech'], ['status' => 'active']);
        $this->hod = User::factory()->create(['role' => 'HOD', 'department' => 'Tech']);
        $this->staff = User::factory()->create([
            'role' => 'Staff', 'department' => 'Tech', 'employee_number' => '132', 'email' => 'staff@loops.test',
        ]);
    }

    private function lateRequest(array $overrides = []): LateWorkRequest
    {
        static $n = 0;
        return LateWorkRequest::create(array_merge([
            'reference_number' => 'LW-2026-9' . str_pad((string) ++$n, 3, '0', STR_PAD_LEFT),
            'user_id' => $this->staff->id,
            'department_id' => $this->dept->id,
            'department_name' => 'Tech',
            'hod_id' => $this->hod->id,
            'type' => 'late',
            'date' => '2026-12-08',
            'job_number' => 'JOB-1',
            'finish_time' => '21:00',
            'next_day' => '10am',
            'status' => 'approved',
        ], $overrides));
    }

    private function punch(string $state, string $time): void
    {
        $this->postJson('/api/attendance-webhook', ['event' => 'punch.received', 'data' => [[
            'user_id' => '132', 'employee_name' => 'Staff', 'punch_state' => $state, 'punch_time' => $time,
        ]]])->assertOk()->assertJson(['processed' => 1]);
    }

    public static function brackets(): array
    {
        return [
            'before 9pm' => ['2026-12-08 20:45:00', 'normal', '20:00'],
            '10:30pm' => ['2026-12-08 22:30:40', '10am', '21:00'],
            '10:31pm' => ['2026-12-08 22:31:00', '11am', '21:00'],
            'midnight' => ['2026-12-09 00:00:10', '11am', '21:00'],
            '12:01am' => ['2026-12-09 00:01:00', 'half', '21:00'],
            '3:00am' => ['2026-12-09 03:00:00', 'half', '21:00'],
            '3:01am' => ['2026-12-09 03:01:00', 'full', '21:00'],
        ];
    }

    #[DataProvider('brackets')]
    public function test_reporting_time_uses_actual_clock_out(string $out, string $key, string $finish): void
    {
        $req = $this->lateRequest(['finish_time' => $finish]);
        $this->punch('CHECK IN', '2026-12-08 09:00:00');
        Mail::assertNothingSent();
        $this->punch('CHECK OUT', $out);

        Mail::assertSent(LateWorkReportTimeUserMail::class, 1);
        Mail::assertSent(LateWorkReportTimeUserMail::class, fn ($m) => $m->hasTo('staff@loops.test')
            && $m->report['key'] === $key
            && $m->reportingDate->format('Y-m-d') === '2026-12-09');
        $this->assertSame($key, $req->fresh()->report_notified_key);
    }

    public function test_retries_do_not_duplicate_but_a_new_bracket_sends_an_update(): void
    {
        $this->lateRequest();
        $this->lateRequest(['job_number' => 'JOB-2']); // same night, second job
        $this->punch('CHECK IN', '2026-12-08 09:00:00');
        $this->punch('CHECK OUT', '2026-12-08 21:10:00');
        $this->punch('CHECK OUT', '2026-12-08 21:10:00');
        $this->punch('CHECK OUT', '2026-12-08 22:00:00');
        Mail::assertSent(LateWorkReportTimeUserMail::class, 1);

        $this->punch('CHECK OUT', '2026-12-09 01:20:00');
        $this->punch('CHECK OUT', '2026-12-08 21:10:00'); // replayed old punch must not win
        Mail::assertSent(LateWorkReportTimeUserMail::class, 2);
        Mail::assertSent(LateWorkReportTimeUserMail::class, fn ($m) => $m->isUpdate && $m->report['key'] === 'half');
    }

    public function test_not_sent_when_unapproved_or_weekend(): void
    {
        $pending = $this->lateRequest(['status' => 'pending']);
        $this->lateRequest(['type' => 'weekend', 'start_time' => '09:00']);
        $this->punch('CHECK OUT', '2026-12-08 22:00:00');
        $this->punch('CHECK IN', '2026-12-08 09:00:00');
        Mail::assertNothingSent();

        // Approval after the punches arrived sends it
        $this->actingAs($this->hod)->post(route('late-work.approve', $pending))->assertRedirect();
        Mail::assertSent(LateWorkReportTimeUserMail::class, 1);
    }

    public function test_early_check_out_after_9pm_is_emailed_from_the_real_time(): void
    {
        $req = $this->lateRequest(['finish_time' => '23:00', 'next_day' => '11am']);
        Carbon::setTestNow('2026-12-08 22:21:00');
        $this->punch('CHECK IN', '2026-12-08 09:00:00');
        $this->punch('CHECK OUT', '2026-12-08 22:20:00');

        $this->assertFalse($req->fresh()->attendance_verification['verified']);
        Mail::assertSent(LateWorkReportTimeUserMail::class, 1);
        Mail::assertSent(LateWorkReportTimeUserMail::class, function ($m) {
            $m->assertSeeInHtml('You clocked out earlier than your requested finish time');
            return $m->report['key'] === '10am';
        });
    }

    public function test_early_check_out_before_9pm_waits_until_the_night_is_over(): void
    {
        $this->lateRequest(['finish_time' => '23:00']);
        Carbon::setTestNow('2026-12-08 19:01:00');
        $this->punch('CHECK IN', '2026-12-08 09:00:00');
        $this->punch('CHECK OUT', '2026-12-08 19:00:00');
        $this->artisan('late-work:send-report-times')->assertSuccessful();
        Mail::assertNothingSent();

        Carbon::setTestNow('2026-12-09 06:05:00');
        $this->artisan('late-work:send-report-times')->assertSuccessful();
        $this->artisan('late-work:send-report-times')->assertSuccessful();
        Mail::assertSent(LateWorkReportTimeUserMail::class, 1);
        Mail::assertSent(LateWorkReportTimeUserMail::class, fn ($m) => $m->report['key'] === 'normal');
    }

    public function test_next_mornings_punch_sends_waiting_email_without_the_scheduler(): void
    {
        $this->lateRequest(['finish_time' => '23:00']);
        Carbon::setTestNow('2026-12-08 19:01:00');
        $this->punch('CHECK IN', '2026-12-08 09:00:00');
        $this->punch('CHECK OUT', '2026-12-08 19:00:00');
        Carbon::setTestNow('2026-12-09 08:30:00');
        $this->punch('CHECK IN', '2026-12-09 08:30:00');
        Mail::assertSent(LateWorkReportTimeUserMail::class, 1);
    }

    public function test_morning_out_punches_never_count_as_late_night(): void
    {
        $this->lateRequest(['finish_time' => '23:00']);
        Carbon::setTestNow('2026-12-08 10:01:00');
        $this->punch('CHECK OUT', '2026-12-08 08:50:00'); // pressed the wrong button
        $this->punch('CHECK IN', '2026-12-08 08:55:00');
        Mail::assertNothingSent();
        $this->punch('CHECK OUT', '2026-12-08 10:00:00');
        Mail::assertNothingSent();
    }

    public function test_clock_out_without_clock_in_is_not_enough(): void
    {
        $this->lateRequest();
        $this->punch('CHECK OUT', '2026-12-08 22:00:00');
        Mail::assertNothingSent();
    }

    public function test_after_midnight_clock_out_does_not_verify_the_following_day(): void
    {
        $this->lateRequest(['date' => '2026-12-09']);
        $this->punch('CHECK OUT', '2026-12-09 01:20:00');
        $this->punch('CHECK IN', '2026-12-09 13:00:00');

        Mail::assertNothingSent();
        $this->assertNull(AttendanceLog::whereDate('attendance_date', '2026-12-09')->first()->clock_out);
    }

    public function test_old_nights_are_not_emailed_and_weekends_and_holidays_are_skipped(): void
    {
        $this->lateRequest(['date' => '2026-12-07']);
        $this->punch('CHECK IN', '2026-12-07 09:00:00');
        Carbon::setTestNow('2026-12-09 08:00:00');
        $this->punch('CHECK OUT', '2026-12-07 22:00:00');
        Mail::assertNothingSent();

        Holiday::create(['date' => '2026-12-14', 'name' => 'Holiday', 'type' => 'public']);
        $this->lateRequest(['date' => '2026-12-11']); // Friday
        Carbon::setTestNow('2026-12-11 22:01:00');
        $this->punch('CHECK IN', '2026-12-11 09:00:00');
        $this->punch('CHECK OUT', '2026-12-11 22:00:00');
        Mail::assertSent(LateWorkReportTimeUserMail::class, fn ($m) => $m->reportingDate->format('Y-m-d') === '2026-12-15');
    }

    public function test_atthub_sync_picks_up_after_midnight_clock_out(): void
    {
        $this->lateRequest();
        Setting::set('atthub_base_url', 'https://atthub.test/api', 'integrations');
        Setting::set('atthub_api_token', 'token', 'integrations');
        $row = fn ($state, $time) => ['user_id' => '132', 'employee_name' => 'Staff', 'punch_state' => $state, 'punch_time' => $time];
        Http::fake(['https://atthub.test/api/attendance*' => Http::response(['data' => [
            $row('CHECK OUT', '2026-12-08 00:30:00'), // belongs to 7 Dec, outside the range
            $row('CHECK IN', '2026-12-08 09:00:00'),
            $row('CHECK OUT', '2026-12-08 18:30:00'),
            $row('CHECK IN', '2026-12-08 19:30:00'),
            $row('CHECK OUT', '2026-12-09 01:20:00'),
        ], 'meta' => ['last_page' => 1]])]);

        app(AttHubService::class)->syncAttendance('2026-12-08', '2026-12-08');

        $this->assertSame(1, AttendanceLog::count());
        $this->assertSame('01:20', AttendanceLog::first()->effective_clock_out);
        Mail::assertSent(LateWorkReportTimeUserMail::class, fn ($m) => $m->report['key'] === 'half');
    }

    private function fakeHr(int ...$statuses): void
    {
        config(['services.lieu_leave.webhook_url' => 'https://hr.test/hook', 'services.lieu_leave.webhook_secret' => 's3cret']);
        $sequence = Http::sequence();
        foreach ($statuses as $status) {
            $sequence->push(['ok' => true], $status);
        }
        Http::fake(['https://hr.test/hook' => $sequence]);
    }

    public function test_recovery_webhook_sends_approver_and_time_to_report(): void
    {
        $this->fakeHr(200, 200);
        $req = $this->lateRequest(['finish_time' => '23:00', 'decided_by' => $this->hod->id, 'decided_at' => now(), 'job_number' => 'LOOPS/2026/0001', 'reason' => 'Launch – phase 2']);
        $this->lateRequest(['job_number' => 'JOB-2']); // same night: one recovery only
        $this->punch('CHECK IN', '2026-12-08 09:00:00');
        Http::assertNothingSent();
        $this->punch('CHECK OUT', '2026-12-08 22:20:00');
        $this->punch('CHECK OUT', '2026-12-08 22:20:00');
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => $r->hasHeader('X-Webhook-Event', 'late_work.recovery')
            && $r->header('Content-Type') === ['application/json']
            && $r->header('X-Webhook-Signature')[0] === hash_hmac('sha256', $r->body(), 's3cret')
            && $r['reference_number'] === $req->reference_number
            && $r['employee']['employee_number'] === '132'
            && $r['work']['actual_clock_out'] === '22:20'
            && $r['late_work_recovery']['approved_by'] === $this->hod->name
            && $r['late_work_recovery']['time_to_report'] === '10:00'
            && $r['late_work_recovery']['reporting_date'] === '2026-12-09');

        $this->punch('CHECK OUT', '2026-12-09 01:20:00');
        Http::assertSent(fn ($r) => $r['event'] === 'late_work.recovery_updated'
            && $r['late_work_recovery']['code'] === 'half'
            && $r['late_work_recovery']['time_to_report'] === null);
    }

    public function test_normal_start_is_emailed_but_not_sent_as_a_recovery(): void
    {
        $this->fakeHr(200);
        $this->lateRequest(['finish_time' => '20:00']);
        $this->punch('CHECK IN', '2026-12-08 09:00:00');
        $this->punch('CHECK OUT', '2026-12-08 20:30:00');
        Mail::assertSent(LateWorkReportTimeUserMail::class, 1);
        Http::assertNothingSent();
    }

    public function test_recovery_already_sent_is_cancelled_when_corrected_to_a_normal_start(): void
    {
        $this->fakeHr(200);
        $this->lateRequest(['finish_time' => '20:00', 'recovery_webhook_key' => '10am']);
        $this->punch('CHECK IN', '2026-12-08 09:00:00');
        $this->punch('CHECK OUT', '2026-12-08 20:30:00');
        Http::assertSent(fn ($r) => $r['event'] === 'late_work.recovery_updated'
            && $r['late_work_recovery']['code'] === 'normal'
            && $r['late_work_recovery']['time_to_report'] === '09:00');
    }

    public function test_failed_recovery_webhook_is_retried_without_repeating_the_email(): void
    {
        $this->fakeHr(500, 200);
        $req = $this->lateRequest();
        $this->punch('CHECK IN', '2026-12-08 09:00:00');
        $this->punch('CHECK OUT', '2026-12-08 22:20:00');
        $this->assertNull($req->fresh()->recovery_webhook_key);

        $this->punch('CHECK OUT', '2026-12-08 22:20:00'); // within the back-off
        Http::assertSentCount(1);

        Carbon::setTestNow('2026-12-09 08:06:00');
        $this->artisan('late-work:send-report-times')->assertSuccessful();
        Http::assertSentCount(2);
        $this->assertSame('10am', $req->fresh()->recovery_webhook_key);
        Mail::assertSent(LateWorkReportTimeUserMail::class, 1);
    }

    public function test_email_content(): void
    {
        $req = $this->lateRequest();
        $this->punch('CHECK IN', '2026-12-08 09:00:00');
        $this->punch('CHECK OUT', '2026-12-08 23:17:00');

        $mail = new LateWorkReportTimeUserMail($req->fresh(), $req->fresh()->actual_next_day_report, Carbon::parse('2026-12-09'));
        $mail->assertHasSubject("Report to work by 11:00 AM on Wed, 09 Dec 2026 - {$req->reference_number}");
        $mail->assertSeeInHtml('11:17 PM');
        $mail->assertSeeInHtml('9:00 AM');

        $this->actingAs($this->staff)->get(route('late-work.index', ['tab' => 'mine']))
            ->assertOk()->assertSee('Next day (by actual clock-out)');
    }

    public function test_settings_toggle_is_admin_only_and_renders(): void
    {
        $this->actingAs($this->staff)->post(route('settings.late-work.update'), ['late_work_recovery_in_hours' => '1', 'recovery_hours' => LateWorkRequest::DEFAULT_RECOVERY_HOURS]);
        $this->assertFalse(LateWorkRequest::recoveryInHours());

        $admin = User::factory()->create(['role' => 'IT Admin']);
        $this->actingAs($admin)->post(route('settings.late-work.update'), ['late_work_recovery_in_hours' => '1', 'recovery_hours' => LateWorkRequest::DEFAULT_RECOVERY_HOURS])->assertRedirect();
        $this->assertTrue(LateWorkRequest::recoveryInHours());
        $this->actingAs($admin)->get(route('settings.index', ['section' => 'late-work']))
            ->assertOk()->assertSee('Send weekday late work in hours')
            ->assertSee('recovery_hours')->assertDontSee('time_to_report');

        $this->actingAs($admin)->post(route('settings.late-work.update'), ['recovery_hours' => LateWorkRequest::DEFAULT_RECOVERY_HOURS])->assertRedirect();
        $this->assertFalse(LateWorkRequest::recoveryInHours());
    }

    public static function recoveryHours(): array
    {
        return [
            ['2026-12-08 22:00:00', 1, '1 hr'],
            ['2026-12-08 23:17:00', 2, '2 hrs'],
            ['2026-12-09 01:20:00', 4, '4 hrs'],
            ['2026-12-09 03:30:00', 8, '8 hrs'],
        ];
    }

    #[DataProvider('recoveryHours')]
    public function test_hours_mode_sends_hours_and_no_reporting_time_anywhere(string $out, int $hours, string $label): void
    {
        Setting::set('late_work_recovery_in_hours', '1', 'late_work');
        $this->fakeHr(200);
        config(['services.hr_api.secret' => 'x']);
        $req = $this->lateRequest(['decided_by' => $this->hod->id, 'decided_at' => now()]);
        $this->punch('CHECK IN', '2026-12-08 09:00:00');
        $this->punch('CHECK OUT', $out);

        $reportingTime = '/(10|11)[:.]00 ?a\.?m|report to work by|Half day off|Full day off|Reporting Time|Clock-in Next/i';

        Mail::assertSent(LateWorkReportTimeUserMail::class, function ($mail) use ($label, $reportingTime) {
            $mail->assertHasSubject("Late work recovery: {$label} - {$mail->lateWorkRequest->reference_number}");
            $mail->assertSeeInHtml($label);
            $this->assertDoesNotMatchRegularExpression($reportingTime, $mail->render());
            return true;
        });

        foreach ([
            \App\Mail\LateWorkDecisionUserMail::class,
            \App\Mail\LateWorkApprovedHRNotificationMail::class,
            \App\Mail\LateWorkSubmittedUserConfirmationMail::class,
            \App\Mail\LateWorkSubmittedHODMail::class,
        ] as $class) {
            $html = (new $class($req->fresh()))->render();
            $this->assertStringContainsString('Late Work Recovery', $html);
            $this->assertDoesNotMatchRegularExpression($reportingTime, $html);
            $this->assertStringNotContainsString('Next-Day Clock-in', $html);
        }

        $check = function (array $recovery) use ($hours, $label) {
            $this->assertSame(['format', 'approved_by', 'recovery_hours', 'label', 'policy'], array_keys($recovery));
            $this->assertSame([$hours, $label, 'hours'], [$recovery['recovery_hours'], $recovery['label'], $recovery['format']]);
            return true;
        };
        Http::assertSent(fn ($r) => $check($r['late_work_recovery']));

        $api = $this->withToken('x')->getJson('/api/hr/entitlements?from=2026-12-01&to=2026-12-09')->assertOk();
        $check($api->json('data.late_work_recoveries.0.late_work_recovery'));

        $this->actingAs($this->staff)->get(route('late-work.index', ['tab' => 'mine']))
            ->assertOk()
            ->assertSee('Recovery: 1 hr')
            ->assertSee('Late work recovery (by actual clock-out)')
            ->assertDontSee('Report by')
            ->assertDontSee('Time to report to work');
    }

    public function test_hours_mode_does_not_email_when_nothing_is_earned(): void
    {
        Setting::set('late_work_recovery_in_hours', '1', 'late_work');
        $this->lateRequest(['finish_time' => '20:00']);
        $this->punch('CHECK IN', '2026-12-08 09:00:00');
        $this->punch('CHECK OUT', '2026-12-08 20:30:00');
        Mail::assertNothingSent();
    }

    public function test_recovery_hours_edited_in_settings_are_used_everywhere(): void
    {
        $this->fakeHr(200);
        config(['services.hr_api.secret' => 'x']);
        $admin = User::factory()->create(['role' => 'IT Admin']);
        $this->actingAs($admin)->post(route('settings.late-work.update'), [
            'late_work_recovery_in_hours' => '1',
            'recovery_hours' => ['10am' => '0.5', '11am' => '1.5', 'half' => '4', 'full' => '8'],
        ])->assertSessionHasNoErrors();

        $this->assertSame(
            ['normal' => 'None', '10am' => '30 minutes', '11am' => '1.5 hrs', 'half' => '4 hrs', 'full' => '8 hrs'],
            LateWorkRequest::recoveryLabels()
        );

        $this->lateRequest(['decided_by' => $this->hod->id, 'decided_at' => now()]);
        $this->punch('CHECK IN', '2026-12-08 09:00:00');
        $this->punch('CHECK OUT', '2026-12-08 23:17:00');

        Mail::assertSent(LateWorkReportTimeUserMail::class, fn ($m) => str_contains($m->render(), '1.5 hrs'));
        Http::assertSent(fn ($r) => $r['late_work_recovery']['recovery_hours'] === 1.5);
        $this->withToken('x')->getJson('/api/hr/entitlements?from=2026-12-01&to=2026-12-09')
            ->assertJsonPath('data.late_work_recoveries.0.late_work_recovery.recovery_hours', 1.5);
        $this->actingAs($this->staff)->get(route('late-work.index', ['tab' => 'mine']))
            ->assertOk()->assertSee('Recovery: 30 minutes')->assertSee('1.5 hrs');
    }

    public function test_invalid_recovery_hours_are_rejected_and_nothing_is_saved(): void
    {
        $admin = User::factory()->create(['role' => 'IT Admin']);
        foreach (['', '0', '-1', '25', '1.1', 'abc'] as $bad) {
            $this->actingAs($admin)->post(route('settings.late-work.update'), [
                'late_work_recovery_in_hours' => '1',
                'recovery_hours' => ['10am' => $bad] + LateWorkRequest::DEFAULT_RECOVERY_HOURS,
            ])->assertRedirect(route('settings.index', ['section' => 'late-work']))
                ->assertSessionHasErrors('recovery_hours.10am');
        }
        $this->assertFalse(LateWorkRequest::recoveryInHours());
        $this->assertSame(['normal' => 0] + LateWorkRequest::DEFAULT_RECOVERY_HOURS, LateWorkRequest::recoveryHours());
    }
}
