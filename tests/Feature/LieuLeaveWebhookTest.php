<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\LateWorkRequest;
use App\Models\Setting;
use App\Models\User;
use App\Services\LieuLeaveWebhookService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class LieuLeaveWebhookTest extends TestCase
{
    use RefreshDatabase;

    private Department $dept;
    private User $staff;
    private User $hod;
    private User $itAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();

        $this->dept = Department::firstOrCreate(
            ['name' => 'Tech'],
            ['status' => 'active']
        );

        $this->hod = User::factory()->create([
            'name' => 'Tech HOD',
            'email' => 'hod.lieu@loops.test',
            'role' => 'HOD',
            'department' => 'Tech',
        ]);

        $this->staff = User::factory()->create([
            'name' => 'Developer Staff',
            'email' => 'dev.lieu@loops.test',
            'role' => 'Staff',
            'department' => 'Tech',
            'employee_number' => 'EMP-042',
            'supervisor_id' => $this->hod->id,
        ]);

        $this->itAdmin = User::factory()->create([
            'name' => 'IT Admin',
            'email' => 'it.lieu@loops.test',
            'role' => 'IT Admin',
            'department' => 'Tech',
        ]);
    }

    private const URL = 'https://hr.loops.test/webhooks/lieu-leave';

    private function fakeHr(): void
    {
        Config::set('services.lieu_leave.webhook_url', self::URL);
        Config::set('services.lieu_leave.webhook_secret', 'lieu-secret-123');
        Http::fake([self::URL => Http::response(['ok' => true], 200)]);
        Carbon::setTestNow('2026-12-12 22:00:00'); // Saturday night
    }

    private function weekendRequest(array $overrides = []): LateWorkRequest
    {
        static $n = 0;
        return LateWorkRequest::create(array_merge([
            'reference_number' => 'LW-2026-7' . str_pad((string) ++$n, 3, '0', STR_PAD_LEFT),
            'user_id' => $this->staff->id,
            'department_id' => $this->dept->id,
            'department_name' => 'Tech',
            'hod_id' => $this->hod->id,
            'type' => 'weekend',
            'date' => '2026-12-12',
            'job_number' => 'JOB-W',
            'start_time' => '09:00',
            'finish_time' => '17:00',
            'lieu' => 'full',
            'status' => 'approved',
            'decided_by' => $this->hod->id,
            'decided_at' => '2026-12-11 12:00:00',
        ], $overrides));
    }

    private function clocked(string $in, string $out, string $date = '12/12/2026'): void
    {
        $this->postJson('/api/attendance-webhook', ['event' => 'punch.received', 'data' => [[
            'user_id' => 'EMP-042', 'employee_name' => 'Developer Staff', 'date' => $date, 'pr_ab' => 'Pr',
            'in' => $in, 'out' => $out, 'in_2' => '00:00', 'out_2' => '00:00',
        ]]])->assertOk();
    }

    public static function fingerprintHours(): array
    {
        return [
            'worked less than the requested 8h' => ['09:00', '14:00', 'half', 0.5, 5.0],
            '7h 59m is still a half day' => ['09:00', '16:59', 'half', 0.5, 7.98],
            'exactly 8h' => ['09:00', '17:00', 'full', 1.0, 8.0],
            'extra hours are capped at the approved 8h' => ['08:00', '20:30', 'full', 1.0, 8.0],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('fingerprintHours')]
    public function test_lieu_leave_count_uses_actual_fingerprint_hours(string $in, string $out, string $code, float $days, float $hours): void
    {
        $this->fakeHr();
        $req = $this->weekendRequest(['status' => 'pending', 'decided_by' => null, 'decided_at' => null]);
        $this->actingAs($this->hod)->post(route('late-work.approve', $req))->assertRedirect();
        Http::assertNothingSent(); // no fingerprints yet

        Carbon::setTestNow('2026-12-13 06:05:00');
        $this->clocked($in, $out);
        $this->clocked($in, $out);

        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => $r->hasHeader('X-Webhook-Event', 'lieu_leave.entitled')
            && $r->header('X-Webhook-Signature')[0] === hash_hmac('sha256', $r->body(), 'lieu-secret-123')
            && $r['reference_number'] === $req->reference_number
            && $r['employee']['employee_number'] === 'EMP-042'
            && $r['approval']['approved_by'] === $this->hod->name
            && (float) $r['lieu_leave_count'] === $days
            && $r['lieu_leave']['code'] === $code
            && (float) $r['work']['duration_hours'] === $hours
            && $r['work']['duration_source'] === 'fingerprint');
        $this->assertSame($days, $req->fresh()->counted_lieu_days);
    }

    public function test_early_clock_out_waits_for_the_day_to_end_and_under_4h_sends_nothing(): void
    {
        $this->fakeHr();
        Carbon::setTestNow('2026-12-12 13:30:00');
        $this->weekendRequest();
        $this->clocked('09:00', '13:30'); // lunch
        Http::assertNothingSent();

        $this->clocked('09:00', '12:00');
        Carbon::setTestNow('2026-12-13 06:05:00');
        $this->artisan('late-work:send-report-times')->assertSuccessful();
        Http::assertNothingSent();
    }

    public function test_two_shifts_in_one_day_share_one_count_and_one_cap(): void
    {
        $this->fakeHr();
        $morning = $this->weekendRequest(['start_time' => '09:00', 'finish_time' => '13:00', 'lieu' => 'half']);
        $afternoon = $this->weekendRequest([
            'start_time' => '14:00', 'finish_time' => '18:00', 'lieu' => 'half',
            'status' => 'pending', 'decided_by' => null, 'decided_at' => null,
        ]);
        $this->clocked('09:00', '18:30');
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => (float) $r['lieu_leave_count'] === 0.5 && $r['work']['worked_duration_hours'] === 9.5);

        // Approving the second shift lifts the day's cap to 8h: one correction, not a second entitlement
        $this->actingAs($this->hod)->post(route('late-work.approve', $afternoon))->assertRedirect();
        Http::assertSentCount(2);
        Http::assertSent(fn ($r) => $r['event'] === 'lieu_leave.updated'
            && $r['reference_number'] === $morning->reference_number
            && (float) $r['lieu_leave_count'] === 1.0);

        $this->actingAs($this->itAdmin)->get(route('late-work.index', ['tab' => 'log', 'month' => '2026-12']))
            ->assertOk()
            ->assertViewHas('stats', fn ($stats) => $stats['lieuDays'] === 1.0)
            ->assertSee('capped at approved');
    }

    public function test_overlapping_requests_do_not_raise_the_cap(): void
    {
        $this->fakeHr();
        $this->weekendRequest();
        $this->weekendRequest(['job_number' => 'JOB-W2']);
        $this->clocked('09:00', '22:00');
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => (float) $r['lieu_leave_count'] === 1.0);
    }

    public function test_entitlement_lowered_by_an_admin_is_respected(): void
    {
        $this->fakeHr();
        $this->weekendRequest(['lieu' => 'half']);
        $this->clocked('09:00', '18:00');
        Http::assertSent(fn ($r) => (float) $r['lieu_leave_count'] === 0.5);
    }

    public function test_previously_sent_entitlement_is_corrected_down_to_zero(): void
    {
        $this->fakeHr();
        $this->weekendRequest(['lieu_webhook_key' => 'full']); // sent on approval before this change
        Carbon::setTestNow('2026-12-13 06:05:00');
        $this->clocked('09:00', '11:00');
        Http::assertSent(fn ($r) => $r['event'] === 'lieu_leave.updated' && (float) $r['lieu_leave_count'] === 0.0);
    }

    public function test_work_from_home_sends_requested_hours_on_approval(): void
    {
        $this->fakeHr();
        $req = $this->weekendRequest(['is_wfh' => true, 'status' => 'pending']);
        $this->actingAs($this->hod)->post(route('late-work.approve', $req))->assertRedirect();
        Http::assertSent(fn ($r) => (float) $r['lieu_leave_count'] === 1.0 && $r['work']['duration_source'] === 'requested_hours');
    }

    public function test_late_approval_still_sends_and_public_holiday_is_categorised(): void
    {
        $this->fakeHr();
        Carbon::setTestNow('2026-12-18 10:00:00');
        $req = $this->weekendRequest(['date' => '2026-12-02', 'is_holiday' => true, 'status' => 'pending', 'decided_at' => null]);
        $this->clocked('09:00', '18:00', '02/12/2026');
        Http::assertNothingSent();
        $this->actingAs($this->hod)->post(route('late-work.approve', $req))->assertRedirect();
        Http::assertSent(fn ($r) => $r['work']['work_category'] === 'public_holiday' && (float) $r['lieu_leave_count'] === 1.0);
    }

    public function test_regular_weekday_late_work_and_under_4h_weekend_do_not_dispatch_lieu_webhook(): void
    {
        $webhookUrl = 'https://hr.loops.test/webhooks/lieu-leave';
        Config::set('services.lieu_leave.webhook_url', $webhookUrl);

        Http::fake([
            $webhookUrl => Http::response(['ok' => true], 200),
        ]);

        $sat = now()->next(Carbon::SATURDAY)->toDateString();
        $weekday = now()->next(Carbon::TUESDAY)->toDateString();

        // Weekday late night
        $this->actingAs($this->staff)->post(route('late-work.store'), [
            'type' => 'late',
            'dept_id' => $this->dept->id,
            'date' => $weekday,
            'finish_time' => '21:30',
            'job_number' => 'JOB-LATE',
            'reason' => 'Evening deploy',
        ])->assertRedirect();
        $lateReq = LateWorkRequest::where('job_number', 'JOB-LATE')->firstOrFail();
        $this->actingAs($this->hod)->post(route('late-work.approve', $lateReq))->assertRedirect();

        // Under 4 hours on weekend (no lieu entitlement)
        $this->actingAs($this->staff)->post(route('late-work.store'), [
            'type' => 'weekend',
            'dept_id' => $this->dept->id,
            'date' => $sat,
            'start_time' => '09:00',
            'finish_time' => '12:00',
            'job_number' => 'JOB-SHORT',
            'reason' => 'Quick check',
        ])->assertRedirect();
        $shortReq = LateWorkRequest::where('job_number', 'JOB-SHORT')->firstOrFail();
        $this->assertNull($shortReq->lieu);
        $this->actingAs($this->hod)->post(route('late-work.approve', $shortReq))->assertRedirect();

        Http::assertNothingSent();
    }

    public function test_it_admin_can_configure_test_and_manually_sync_lieu_leave_webhook(): void
    {
        $webhookUrl = 'https://hr.loops.test/webhooks/lieu-leave';
        Http::fake([
            $webhookUrl => Http::response(['ok' => true], 200),
        ]);

        // Save webhook URL via Settings endpoint
        $this->actingAs($this->itAdmin)->post(route('settings.webhook.update'), [
            'lieu_leave_webhook_url' => $webhookUrl,
            'lieu_leave_webhook_secret' => 'sec-999',
        ])->assertRedirect(route('settings.index', ['section' => 'webhook']));

        $this->assertSame($webhookUrl, Setting::get('lieu_leave_webhook_url'));

        // Test endpoint from Settings
        $this->actingAs($this->itAdmin)
            ->postJson(route('settings.webhook.lieu-leave.test'))
            ->assertOk()
            ->assertJsonPath('success', true);

        // Approved weekend request can be manually synced by IT Admin, forbidden for non-IT-Admin
        $req = LateWorkRequest::create([
            'reference_number' => 'LW-2026-8888',
            'user_id' => $this->staff->id,
            'department_id' => $this->dept->id,
            'department_name' => 'Tech',
            'hod_id' => $this->hod->id,
            'type' => 'weekend',
            'date' => now()->next(Carbon::SATURDAY)->toDateString(),
            'is_holiday' => false,
            'job_number' => 'JOB-SYNC',
            'reason' => 'Sync test',
            'start_time' => '09:00',
            'finish_time' => '18:00',
            'lieu' => 'full',
            'status' => 'approved',
            'decided_by' => $this->hod->id,
            'decided_at' => now(),
        ]);

        // Nothing to send until the fingerprints are in
        $this->actingAs($this->itAdmin)
            ->post(route('late-work.send-lieu-webhook', $req))
            ->assertSessionHas('error');
        \App\Models\AttendanceLog::create([
            'crm_user_id' => $this->staff->id,
            'attendance_user_id' => 'EMP-042',
            'attendance_date' => $req->date->toDateString(),
            'clock_in' => '09:00',
            'clock_out' => '18:00',
        ]);
        Carbon::setTestNow($req->date->copy()->setTime(20, 0));

        $this->actingAs($this->staff)
            ->post(route('late-work.send-lieu-webhook', $req))
            ->assertStatus(403);

        $this->actingAs($this->itAdmin)
            ->post(route('late-work.send-lieu-webhook', $req))
            ->assertRedirect();

        Http::assertSent(function ($request) use ($webhookUrl) {
            $data = $request->data();
            return $request->url() === $webhookUrl
                && ($data['event'] ?? null) === 'lieu_leave.entitled'
                && ($data['reference_number'] ?? null) === 'LW-2026-8888';
        });

        // Artisan test command
        $this->artisan('webhook:lieu-leave-test', ['--request' => 'LW-2026-8888'])
            ->expectsOutputToContain('SUCCESS')
            ->assertExitCode(0);
    }

    public function test_unconfigured_lieu_webhook_skips_silently_on_approval(): void
    {
        Config::set('services.lieu_leave.webhook_url', null);
        Setting::set('lieu_leave_webhook_url', null, 'integrations');

        $sat = now()->next(Carbon::SATURDAY)->toDateString();

        $this->actingAs($this->staff)->post(route('late-work.store'), [
            'type' => 'weekend',
            'dept_id' => $this->dept->id,
            'date' => $sat,
            'start_time' => '09:00',
            'finish_time' => '18:00',
            'job_number' => 'JOB-NONE',
            'reason' => 'No URL configured',
        ])->assertRedirect();

        $req = LateWorkRequest::where('job_number', 'JOB-NONE')->firstOrFail();
        $this->actingAs($this->hod)->post(route('late-work.approve', $req))
            ->assertRedirect()
            ->assertSessionHas('success');

        Http::assertNothingSent();
    }

    public function test_hod_is_warned_and_email_shows_actual_times_when_hours_fall_short(): void
    {
        $this->fakeHr();
        $this->staff->update(['name' => "Dev O'Staff"]);
        $req = $this->weekendRequest(['status' => 'pending', 'decided_by' => null, 'decided_at' => null]);
        Carbon::setTestNow('2026-12-13 10:00:00');
        $this->clocked('09:00', '14:01');

        $this->actingAs($this->hod)->get(route('late-work.index', ['tab' => 'approve']))
            ->assertOk()
            ->assertSee('Employee did not complete the requested hours')
            ->assertSee('9:00 AM – 2:01 PM')
            ->assertSee('2h 59m short')
            ->assertSee('instead of Full day (1.0)')
            ->assertSee('Approve anyway?', false);

        // The HOD can still approve; leave follows the actual hours
        $this->actingAs($this->hod)->post(route('late-work.approve', $req))->assertRedirect();
        Mail::assertSent(\App\Mail\LateWorkDecisionUserMail::class, function ($mail) {
            $mail->assertSeeInHtml('9:00 AM – 2:01 PM (5h 1m)');
            $mail->assertSeeInHtml('2h 59m short of the 8h requested');
            $mail->assertSeeInHtml('Lieu Leave (Half day (0.5))');
            $mail->assertDontSeeInHtml('Full day');
            return true;
        });
        $hrMail = new \App\Mail\LateWorkApprovedHRNotificationMail($req->fresh());
        $hrMail->assertSeeInHtml('9:00 AM – 2:01 PM (5h 1m)');
        $hrMail->assertSeeInHtml('Half day (0.5)');
        Http::assertSent(fn ($r) => (float) $r['lieu_leave_count'] === 0.5);
    }

    public function test_no_warning_when_hours_are_met_or_not_known_yet(): void
    {
        $this->fakeHr();
        Carbon::setTestNow('2026-12-12 13:30:00');
        $req = $this->weekendRequest(['status' => 'pending']);
        $this->assertNull($req->hours_shortfall);
        $mail = new \App\Mail\LateWorkDecisionUserMail($this->weekendRequest());
        $mail->assertSeeInHtml('Not recorded yet');
        $mail->assertSeeInHtml('to be confirmed from fingerprint times');

        $this->clocked('09:00', '13:00'); // lunch, day not over
        $this->assertNull($req->fresh()->hours_shortfall);

        Carbon::setTestNow('2026-12-12 17:30:00');
        $this->clocked('09:00', '17:00');
        $this->assertNull($req->fresh()->hours_shortfall);
        $this->actingAs($this->hod)->get(route('late-work.index', ['tab' => 'approve']))
            ->assertOk()->assertDontSee('did not complete the requested hours');
    }

    public function test_email_says_none_when_under_four_hours_were_worked(): void
    {
        $this->fakeHr();
        Carbon::setTestNow('2026-12-13 10:00:00');
        $this->clocked('09:00', '11:30');
        $mail = new \App\Mail\LateWorkDecisionUserMail($this->weekendRequest());
        $mail->assertSeeInHtml('Lieu Leave (None - under 4 hours counted)');
    }
}
