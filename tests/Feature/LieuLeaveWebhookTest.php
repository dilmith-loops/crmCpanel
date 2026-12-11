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

    public function test_weekend_approval_dispatches_signed_lieu_leave_webhook_for_half_full_and_one_and_half_days(): void
    {
        $webhookUrl = 'https://hr.loops.test/webhooks/lieu-leave';
        Config::set('services.lieu_leave.webhook_url', $webhookUrl);
        Config::set('services.lieu_leave.webhook_secret', 'lieu-secret-123');

        Http::fake([
            $webhookUrl => Http::response(['ok' => true], 200),
        ]);

        $sat = now()->next(Carbon::SATURDAY)->toDateString();

        // 1. Half day (5 hours: 09:00 - 14:00)
        $this->actingAs($this->staff)->post(route('late-work.store'), [
            'type' => 'weekend',
            'dept_id' => $this->dept->id,
            'date' => $sat,
            'start_time' => '09:00',
            'finish_time' => '14:00',
            'job_number' => 'JOB-HALF',
            'reason' => 'Weekend sprint patch',
        ])->assertRedirect();

        $halfReq = LateWorkRequest::where('job_number', 'JOB-HALF')->firstOrFail();
        $this->assertSame('half', $halfReq->lieu);

        // Must not fire before approval
        Http::assertNothingSent();

        $this->actingAs($this->hod)->post(route('late-work.approve', $halfReq))->assertRedirect();

        Http::assertSent(function ($request) use ($webhookUrl, $halfReq) {
            $data = $request->data();
            $sig = $request->header('X-Webhook-Signature')[0] ?? null;

            return $request->url() === $webhookUrl
                && ($request->header('X-Webhook-Event')[0] ?? null) === 'lieu_leave.entitled'
                && ($request->header('X-Webhook-Token')[0] ?? null) === 'lieu-secret-123'
                && !empty($sig)
                && $data['reference_number'] === $halfReq->reference_number
                && $data['employee']['employee_number'] === 'EMP-042'
                && $data['work']['work_category'] === 'weekend'
                && $data['lieu_leave']['code'] === 'half'
                && (float) $data['lieu_leave']['days'] === 0.5
                && $data['lieu_leave']['entitled'] === 'Entitled: Half Day Leave (0.5 day)';
        });

        // 2. Full day (9 hours: 09:00 - 18:00)
        $this->actingAs($this->staff)->post(route('late-work.store'), [
            'type' => 'weekend',
            'dept_id' => $this->dept->id,
            'date' => $sat,
            'start_time' => '09:00',
            'finish_time' => '18:00',
            'job_number' => 'JOB-FULL',
            'reason' => 'Server migration',
        ])->assertRedirect();

        $fullReq = LateWorkRequest::where('job_number', 'JOB-FULL')->firstOrFail();
        $this->actingAs($this->hod)->post(route('late-work.approve', $fullReq))->assertRedirect();

        Http::assertSent(function ($request) use ($fullReq) {
            $data = $request->data();
            return $data['reference_number'] === $fullReq->reference_number
                && $data['lieu_leave']['code'] === 'full'
                && (float) $data['lieu_leave']['days'] === 1.0
                && $data['lieu_leave']['entitled'] === 'Entitled: Full Day Leave (1.0 day)';
        });

        // 3. 1.5 days (13 hours: 08:00 - 21:00)
        $this->actingAs($this->staff)->post(route('late-work.store'), [
            'type' => 'weekend',
            'dept_id' => $this->dept->id,
            'date' => $sat,
            'start_time' => '08:00',
            'finish_time' => '21:00',
            'job_number' => 'JOB-15D',
            'reason' => 'Full launch rollout',
        ])->assertRedirect();

        $oneAndHalfReq = LateWorkRequest::where('job_number', 'JOB-15D')->firstOrFail();
        $this->actingAs($this->hod)->post(route('late-work.approve', $oneAndHalfReq))->assertRedirect();

        Http::assertSent(function ($request) use ($oneAndHalfReq) {
            $data = $request->data();
            return $data['reference_number'] === $oneAndHalfReq->reference_number
                && $data['lieu_leave']['code'] === 'one_and_half'
                && (float) $data['lieu_leave']['days'] === 1.5
                && $data['lieu_leave']['entitled'] === 'Entitled: 1 Day & Half Day Leave (1.5 days)';
        });
    }

    public function test_public_holiday_work_dispatches_webhook_with_public_holiday_category(): void
    {
        $webhookUrl = 'https://hr.loops.test/webhooks/lieu-leave';
        Setting::set('lieu_leave_webhook_url', $webhookUrl, 'integrations');

        Http::fake([
            $webhookUrl => Http::response(['ok' => true], 200),
        ]);

        $weekday = now()->next(Carbon::WEDNESDAY)->toDateString();

        $this->actingAs($this->staff)->post(route('late-work.store'), [
            'type' => 'weekend',
            'dept_id' => $this->dept->id,
            'date' => $weekday,
            'is_holiday' => '1',
            'start_time' => '09:00',
            'finish_time' => '18:00',
            'job_number' => 'JOB-HOL-01',
            'reason' => 'Poya day support shift',
        ])->assertRedirect();

        $holReq = LateWorkRequest::where('job_number', 'JOB-HOL-01')->firstOrFail();
        $this->actingAs($this->hod)->post(route('late-work.approve', $holReq))->assertRedirect();

        Http::assertSent(function ($request) use ($holReq) {
            $data = $request->data();
            return $data['reference_number'] === $holReq->reference_number
                && $data['work']['work_category'] === 'public_holiday'
                && $data['work']['is_public_holiday'] === true
                && $data['lieu_leave']['entitled'] === 'Entitled: Full Day Leave (1.0 day)';
        });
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
}
