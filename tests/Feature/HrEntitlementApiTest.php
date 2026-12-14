<?php

namespace Tests\Feature;

use App\Models\AttendanceLog;
use App\Models\LateWorkRequest;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HrEntitlementApiTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;
    private User $hod;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-14 09:00:00');
        config(['services.hr_api.secret' => 'hr-secret']);
        $this->hod = User::factory()->create(['name' => 'Sample HOD']);
        $this->staff = User::factory()->create(['employee_number' => '000132']);
    }

    private function approved(array $overrides): LateWorkRequest
    {
        static $n = 0;
        return LateWorkRequest::create(array_merge([
            'reference_number' => 'LW-2026-6' . str_pad((string) ++$n, 3, '0', STR_PAD_LEFT),
            'user_id' => $this->staff->id,
            'department_name' => 'Tech',
            'job_number' => 'LOOPS/2026/0001',
            'status' => 'approved',
            'decided_by' => $this->hod->id,
            'decided_at' => now(),
        ], $overrides));
    }

    private function clocked(string $date, string $in, string $out): void
    {
        AttendanceLog::create([
            'crm_user_id' => $this->staff->id, 'attendance_user_id' => '132',
            'attendance_date' => $date, 'clock_in' => $in, 'clock_out' => $out,
        ]);
    }

    private function fetch(string $query = '')
    {
        return $this->withToken('hr-secret')->getJson('/api/hr/entitlements' . $query);
    }

    public function test_secret_is_required_and_api_is_closed_when_unconfigured(): void
    {
        $this->getJson('/api/hr/entitlements')->assertStatus(401);
        $this->withToken('wrong')->getJson('/api/hr/entitlements')->assertStatus(401);
        $this->flushHeaders()->getJson('/api/hr/entitlements?secret=hr-secret')->assertStatus(401);
        $this->flushHeaders()->withHeader('X-API-Secret', 'hr-secret')->getJson('/api/hr/entitlements')->assertOk();

        config(['services.hr_api.secret' => '']);
        $this->flushHeaders()->getJson('/api/hr/entitlements')->assertStatus(503);
    }

    public function test_returns_recoveries_and_lieu_leave_once_per_day(): void
    {
        $late = ['type' => 'late', 'finish_time' => '21:00'];
        $weekend = ['type' => 'weekend', 'start_time' => '09:00', 'finish_time' => '17:00', 'lieu' => 'full'];
        $this->approved($late + ['date' => '2026-12-10']);
        $known = $this->approved($late + ['date' => '2026-12-10', 'recovery_webhook_key' => '10am']);
        $this->approved($late + ['date' => '2026-12-09']); // normal start
        $this->approved($weekend + ['date' => '2026-12-12']);
        $this->approved($weekend + ['date' => '2026-12-12']);
        $this->approved($weekend + ['date' => '2026-12-13', 'status' => 'pending']);
        $this->approved($late + ['date' => '2026-12-14']); // not finished
        $this->clocked('2026-12-09', '09:00', '20:00');
        $this->clocked('2026-12-10', '09:00', '22:20');
        $this->clocked('2026-12-12', '09:00', '14:00');
        $this->clocked('2026-12-13', '09:00', '17:00');
        $this->clocked('2026-12-14', '08:00', '08:30');

        $this->fetch()->assertOk()
            ->assertJsonPath('from', '2026-11-14')
            ->assertJsonPath('to', '2026-12-14')
            ->assertJsonCount(1, 'data.late_work_recoveries')
            ->assertJsonCount(1, 'data.lieu_leaves')
            ->assertJsonPath('data.late_work_recoveries.0.reference_number', $known->reference_number)
            ->assertJsonPath('data.late_work_recoveries.0.late_work_recovery.approved_by', 'Sample HOD')
            ->assertJsonPath('data.late_work_recoveries.0.late_work_recovery.time_to_report', '10:00')
            ->assertJsonPath('data.lieu_leaves.0.lieu_leave_count', 0.5);

        $this->fetch('?type=lieu_leave&employee_number=132')
            ->assertJsonCount(0, 'data.late_work_recoveries')->assertJsonCount(1, 'data.lieu_leaves');
        $this->fetch('?employee_number=999')->assertJsonCount(0, 'data.lieu_leaves');
        $this->fetch('?from=2026-12-11&to=2026-12-12')
            ->assertJsonCount(0, 'data.late_work_recoveries')->assertJsonCount(1, 'data.lieu_leaves');
    }

    public function test_rejects_bad_ranges(): void
    {
        foreach (['?from=12/12/2026', '?from=2026-01-01&to=2026-12-01', '?from=2026-12-12&to=2026-12-01', '?type=salary', '?from[]=x'] as $query) {
            $this->fetch($query)->assertStatus(422)->assertJsonPath('success', false);
        }
    }
}
