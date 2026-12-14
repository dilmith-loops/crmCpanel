<?php

namespace Tests\Feature;

use App\Models\AttendanceLog;
use App\Models\Department;
use App\Models\LateWorkRequest;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AttendanceWebhookTest extends TestCase
{
    use RefreshDatabase;

    public function test_attendance_webhook_stores_and_updates_punch_data_and_links_user(): void
    {
        $user = User::factory()->create([
            'name' => 'Kavindi Witharana',
            'email' => 'kavindi@test.com',
            'role' => 'Staff',
            'employee_number' => '000207',
        ]);

        $payload = [
            'event' => 'punch.received',
            'webhook_id' => 1,
            'sent_at' => '2026-12-01T07:17:45.116Z',
            'count' => 1,
            'data' => [
                [
                    'user_id' => '000207',
                    'employee_name' => 'Kavindi Witharana',
                    'date' => '01/10/2026',
                    'day' => 'Working Day',
                    'pr_ab' => 'Pr',
                    'in' => '09:30',
                    'out' => '16:53',
                    'in_2' => '00:00',
                    'out_2' => '00:00',
                    'late' => '00:07',
                ],
            ],
        ];

        $response = $this->postJson('/api/attendance-webhook', $payload);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'event' => 'punch.received',
                'processed' => 1,
                'matched_users' => 1,
            ]);

        $this->assertDatabaseHas('attendance_logs', [
            'crm_user_id' => $user->id,
            'attendance_user_id' => '000207',
            'attendance_date' => '2026-10-01',
            'pr_ab' => 'Pr',
            'clock_in' => '09:30',
            'clock_out' => '16:53',
            'late_duration' => '00:07',
        ]);

        // Subsequent punch update for same user & date should upsert rather than duplicate
        $payload['data'][0]['out'] = '21:15';
        $this->postJson('/api/attendance-webhook', $payload)->assertStatus(200);

        $this->assertSame(1, AttendanceLog::count());
        $this->assertDatabaseHas('attendance_logs', [
            'attendance_user_id' => '000207',
            'attendance_date' => '2026-10-01',
            'clock_out' => '21:15',
        ]);
    }

    public function test_late_night_request_verifies_against_actual_clockin_and_clockout_times(): void
    {
        $dept = Department::firstOrCreate(
            ['name' => 'Creative'],
            ['group' => 'SBU', 'status' => 'active']
        );

        $staff = User::factory()->create([
            'name' => 'Kavindi Witharana',
            'email' => 'kavindi@test.com',
            'role' => 'Staff',
            'department' => 'Creative',
            'employee_number' => '000207',
        ]);

        $hod = User::factory()->create([
            'name' => 'Creative HOD',
            'email' => 'hod@test.com',
            'role' => 'HOD',
            'department' => 'Creative',
        ]);

        // Request 1: 2026-10-01 until 21:00, actual out is 16:53 -> Not Verified
        $earlyReq = LateWorkRequest::create([
            'reference_number' => 'LW-2026-0001',
            'user_id' => $staff->id,
            'department_id' => $dept->id,
            'department_name' => $dept->name,
            'hod_id' => $hod->id,
            'type' => 'late',
            'date' => '2026-10-01',
            'job_number' => 'JOB-101',
            'job_label' => 'Campaign Work',
            'reason' => 'Client deck',
            'finish_time' => '21:00',
            'status' => 'pending',
        ]);

        // Request 2: 2026-10-02 until 21:00, actual out is 21:25 -> Verified
        $verifiedReq = LateWorkRequest::create([
            'reference_number' => 'LW-2026-0002',
            'user_id' => $staff->id,
            'department_id' => $dept->id,
            'department_name' => $dept->name,
            'hod_id' => $hod->id,
            'type' => 'late',
            'date' => '2026-10-02',
            'job_number' => 'JOB-102',
            'job_label' => 'Video Render',
            'reason' => 'Render export',
            'finish_time' => '21:00',
            'status' => 'pending',
        ]);

        // Request 3: 2026-10-03 no attendance data -> Data Not Available
        $missingReq = LateWorkRequest::create([
            'reference_number' => 'LW-2026-0003',
            'user_id' => $staff->id,
            'department_id' => $dept->id,
            'department_name' => $dept->name,
            'hod_id' => $hod->id,
            'type' => 'late',
            'date' => '2026-10-03',
            'job_number' => 'JOB-103',
            'job_label' => 'Design',
            'reason' => 'Revisions',
            'finish_time' => '21:00',
            'status' => 'pending',
        ]);

        $this->postJson('/api/attendance-webhook', [
            'event' => 'punch.received',
            'webhook_id' => 1,
            'sent_at' => '2026-12-01T07:17:45.116Z',
            'count' => 2,
            'data' => [
                [
                    'user_id' => '000207',
                    'employee_name' => 'Kavindi Witharana',
                    'date' => '01/10/2026',
                    'day' => 'Working Day',
                    'pr_ab' => 'Pr',
                    'in' => '09:30',
                    'out' => '16:53',
                    'in_2' => '00:00',
                    'out_2' => '00:00',
                    'late' => '00:07',
                ],
                [
                    'user_id' => '000207',
                    'employee_name' => 'Kavindi Witharana',
                    'date' => '02/10/2026',
                    'day' => 'Working Day',
                    'pr_ab' => 'Pr',
                    'in' => '09:00',
                    'out' => '21:25',
                    'in_2' => '00:00',
                    'out_2' => '00:00',
                    'late' => '00:00',
                ],
            ],
        ])->assertStatus(200);

        $earlyAtt = $earlyReq->fresh()->attendance_verification;
        $this->assertSame('unverified', $earlyAtt['status']);
        $this->assertFalse($earlyAtt['verified']);
        $this->assertSame('Not Verified', $earlyAtt['label']);
        $this->assertSame('9:30 AM', $earlyAtt['clock_in']);
        $this->assertSame('4:53 PM', $earlyAtt['clock_out']);

        $verifiedAtt = $verifiedReq->fresh()->attendance_verification;
        $this->assertSame('verified', $verifiedAtt['status']);
        $this->assertTrue($verifiedAtt['verified']);
        $this->assertSame('Verified', $verifiedAtt['label']);
        $this->assertSame('9:00 AM', $verifiedAtt['clock_in']);
        $this->assertSame('9:25 PM', $verifiedAtt['clock_out']);

        $missingAtt = $missingReq->fresh()->attendance_verification;
        $this->assertSame('unavailable', $missingAtt['status']);
        $this->assertNull($missingAtt['verified']);
        $this->assertSame('Data Not Available', $missingAtt['label']);
        $this->assertSame('Attendance data is not available', $missingAtt['summary']);

        // Verify UI renders clock times, verified/not verified badges, and unavailable message
        $page = $this->actingAs($staff)->get(route('late-work.index', ['tab' => 'mine']));
        $page->assertStatus(200)
            ->assertSee('Not Verified')
            ->assertSee('Verified')
            ->assertSee('Data Not Available')
            ->assertSee('Attendance data is not available')
            ->assertSee('9:30 AM')
            ->assertSee('4:53 PM')
            ->assertSee('9:25 PM');
    }

    public function test_fallback_name_matching_and_after_midnight_clockout_verification(): void
    {
        $dept = Department::firstOrCreate(
            ['name' => 'Tech'],
            ['group' => 'SBU', 'status' => 'active']
        );

        // User without employee_number set should match by employee_name
        $staff = User::factory()->create([
            'name' => 'Kavindi Witharana',
            'email' => 'kavindi2@test.com',
            'role' => 'Staff',
            'department' => 'Tech',
            'employee_number' => null,
        ]);

        $req = LateWorkRequest::create([
            'reference_number' => 'LW-2026-0010',
            'user_id' => $staff->id,
            'department_id' => $dept->id,
            'department_name' => $dept->name,
            'type' => 'late',
            'date' => '2026-10-05',
            'job_number' => 'JOB-200',
            'finish_time' => '01:00',
            'status' => 'approved',
        ]);

        $this->postJson('/api/attendance-webhook', [
            'event' => 'punch.received',
            'webhook_id' => 2,
            'sent_at' => '2026-10-06T01:30:00Z',
            'count' => 1,
            'data' => [
                [
                    'user_id' => '000999',
                    'employee_name' => 'Kavindi Witharana',
                    'date' => '05/10/2026',
                    'day' => 'Working Day',
                    'pr_ab' => 'Pr',
                    'in' => '09:15',
                    'out' => '18:30',
                    'in_2' => '20:00',
                    'out_2' => '01:20',
                    'late' => '00:00',
                ],
            ],
        ])->assertStatus(200);

        $att = $req->fresh()->attendance_verification;
        $this->assertSame('verified', $att['status']);
        $this->assertTrue($att['verified']);
        $this->assertSame('9:15 AM', $att['clock_in']);
        $this->assertSame('1:20 AM', $att['effective_out']);
    }

    public function test_weekend_request_and_csv_export_include_attendance_verification(): void
    {
        $dept = Department::firstOrCreate(
            ['name' => 'Digital'],
            ['group' => 'SBU', 'status' => 'active']
        );

        $hr = User::factory()->create([
            'name' => 'HR Manager',
            'email' => 'hr@test.com',
            'role' => 'HR Admin',
        ]);

        $staff = User::factory()->create([
            'name' => 'John Dev',
            'email' => 'john@test.com',
            'role' => 'Staff',
            'department' => 'Digital',
            'employee_number' => '208',
        ]);

        $req = LateWorkRequest::create([
            'reference_number' => 'LW-2026-0020',
            'user_id' => $staff->id,
            'department_id' => $dept->id,
            'department_name' => $dept->name,
            'type' => 'weekend',
            'date' => '2026-10-10',
            'job_number' => 'JOB-300',
            'start_time' => '09:00',
            'finish_time' => '17:00',
            'lieu' => 'full',
            'status' => 'approved',
        ]);

        // Leading-zero attendance_user_id "000208" should match CRM "208"
        $this->postJson('/api/attendance-webhook', [
            'event' => 'punch.received',
            'webhook_id' => 3,
            'data' => [
                [
                    'user_id' => '000208',
                    'employee_name' => 'John Dev',
                    'date' => '10/10/2026',
                    'day' => 'Weekend',
                    'pr_ab' => 'Pr',
                    'in' => '08:55',
                    'out' => '17:10',
                    'in_2' => '00:00',
                    'out_2' => '00:00',
                    'late' => '00:00',
                ],
            ],
        ])->assertStatus(200);

        $att = $req->fresh()->attendance_verification;
        $this->assertSame('verified', $att['status']);
        $this->assertTrue($att['verified']);

        $csv = $this->actingAs($hr)->get(route('late-work.export-csv', ['month' => '2026-10']));
        $csv->assertStatus(200);
        $content = $csv->streamedContent();
        $this->assertStringContainsString('Actual Clock In', $content);
        $this->assertStringContainsString('Actual Clock Out', $content);
        $this->assertStringContainsString('Attendance Verification', $content);
        $this->assertStringContainsString('8:55 AM', $content);
        $this->assertStringContainsString('5:10 PM', $content);
        $this->assertStringContainsString('Verified', $content);
    }

    public function test_admin_can_add_and_update_employee_number_on_user_and_link_logs(): void
    {
        $admin = User::factory()->create([
            'name' => 'IT Admin',
            'email' => 'it@test.com',
            'role' => 'IT Admin',
        ]);

        // Unlinked webhook punch arrives before user's employee_number is added
        $this->postJson('/api/attendance-webhook', [
            'event' => 'punch.received',
            'webhook_id' => 4,
            'data' => [
                [
                    'user_id' => '000315',
                    'employee_name' => 'Different Biometric Name',
                    'date' => '15/10/2026',
                    'day' => 'Working Day',
                    'pr_ab' => 'Pr',
                    'in' => '09:00',
                    'out' => '21:30',
                    'in_2' => '00:00',
                    'out_2' => '00:00',
                    'late' => '00:00',
                ],
            ],
        ])->assertStatus(200);

        $this->actingAs($admin)->post(route('users.store'), [
            'name' => 'Amaya Silva',
            'email' => 'amaya@test.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'Staff',
            'department' => 'Creative',
            'employee_number' => '000315',
        ])->assertRedirect(route('users.index'));

        $created = User::where('email', 'amaya@test.com')->firstOrFail();
        $this->assertSame('000315', $created->employee_number);

        $this->assertDatabaseHas('attendance_logs', [
            'attendance_user_id' => '000315',
            'crm_user_id' => $created->id,
        ]);

        $this->actingAs($admin)->get(route('users.index'))
            ->assertStatus(200)
            ->assertSee('Employee No.')
            ->assertSee('000315');

        $this->actingAs($admin)->get(route('users.edit', $created))
            ->assertStatus(200)
            ->assertSee('Employee Number')
            ->assertSee('000315');
    }

    public function test_atthub_raw_punch_webhook_aggregates_in_and_out_punches(): void
    {
        $dept = Department::firstOrCreate(
            ['name' => 'Tech'],
            ['group' => 'SBU', 'status' => 'active']
        );

        $staff = User::factory()->create([
            'name' => 'Sahan Perera',
            'email' => 'sahan@test.com',
            'role' => 'Staff',
            'department' => 'Tech',
            'employee_number' => '132',
        ]);

        $req = LateWorkRequest::create([
            'reference_number' => 'LW-2026-0100',
            'user_id' => $staff->id,
            'department_id' => $dept->id,
            'department_name' => $dept->name,
            'type' => 'late',
            'date' => '2026-11-05',
            'job_number' => 'JOB-500',
            'finish_time' => '22:00',
            'status' => 'pending',
        ]);

        // Raw CHECK IN punch arrives via webhook
        $this->postJson('/api/attendance-webhook', [
            'event' => 'punch.received',
            'webhook_id' => 5,
            'data' => [
                [
                    'id' => 619,
                    'user_id' => '132',
                    'employee_name' => 'Sahan',
                    'punch_state' => 'CHECK IN',
                    'verify_type' => 'Fingerprint',
                    'punch_time' => '2026-11-05 08:58:17',
                ],
            ],
        ])->assertStatus(200)->assertJson(['processed' => 1, 'matched_users' => 1]);

        // Raw CHECK OUT punch arrives later via webhook
        $this->postJson('/api/attendance-webhook', [
            'event' => 'punch.received',
            'webhook_id' => 5,
            'data' => [
                [
                    'id' => 620,
                    'user_id' => '132',
                    'employee_name' => 'Sahan',
                    'punch_state' => 'CHECK OUT',
                    'verify_type' => 'Fingerprint',
                    'punch_time' => '2026-11-05 23:17:38',
                ],
            ],
        ])->assertStatus(200)->assertJson(['processed' => 1, 'matched_users' => 1]);

        $this->assertDatabaseHas('attendance_logs', [
            'attendance_user_id' => '132',
            'attendance_date' => '2026-11-05',
            'clock_in' => '08:58',
            'clock_out' => '23:17',
        ]);

        $att = $req->fresh()->attendance_verification;
        $this->assertSame('verified', $att['status']);
        $this->assertSame('8:58 AM', $att['clock_in']);
        $this->assertSame('11:17 PM', $att['clock_out']);
    }

    public function test_atthub_api_syncs_employees_and_attendance_punches(): void
    {
        $dept = Department::firstOrCreate(
            ['name' => 'Tech'],
            ['group' => 'SBU', 'status' => 'active']
        );

        $hr = User::factory()->create([
            'name' => 'HR Admin',
            'email' => 'hr-sync@test.com',
            'role' => 'HR Admin',
        ]);

        $staff = User::factory()->create([
            'name' => 'Sahan Perera',
            'email' => 'sahan2@test.com',
            'role' => 'Staff',
            'department' => 'Tech',
            'employee_number' => null,
        ]);

        $req = LateWorkRequest::create([
            'reference_number' => 'LW-2026-0101',
            'user_id' => $staff->id,
            'department_id' => $dept->id,
            'department_name' => $dept->name,
            'type' => 'late',
            'date' => '2026-11-04',
            'job_number' => 'JOB-501',
            'finish_time' => '21:30',
            'status' => 'approved',
        ]);

        Setting::set('atthub_base_url', 'https://uat.loopsintegrated.co/atthub/api', 'integrations');
        Setting::set('atthub_api_token', 'test_token_123', 'integrations');

        Http::fake([
            'https://uat.loopsintegrated.co/atthub/api/employees*' => Http::response([
                'data' => [
                    ['user_id' => '132', 'name' => 'Sahan'],
                ],
                'meta' => ['total' => 1, 'per_page' => 200, 'current_page' => 1, 'last_page' => 1],
            ], 200),
            'https://uat.loopsintegrated.co/atthub/api/attendance*' => Http::response([
                'data' => [
                    [
                        'id' => 617,
                        'user_id' => '132',
                        'employee_name' => 'Sahan',
                        'punch_state' => 'CHECK IN',
                        'punch_time' => '2026-11-04 09:22:40',
                    ],
                    [
                        'id' => 618,
                        'user_id' => '132',
                        'employee_name' => 'Sahan',
                        'punch_state' => 'CHECK OUT',
                        'punch_time' => '2026-11-04 21:57:37',
                    ],
                ],
                'meta' => ['total' => 2, 'per_page' => 500, 'current_page' => 1, 'last_page' => 1],
            ], 200),
        ]);

        $this->actingAs($hr)->post(route('late-work.sync-attendance'), [
            'tab' => 'log',
            'month' => '2026-11',
        ])->assertRedirect(route('late-work.index', ['tab' => 'log', 'month' => '2026-11']));

        $this->assertSame('132', $staff->fresh()->employee_number);

        $att = $req->fresh()->attendance_verification;
        $this->assertSame('verified', $att['status']);
        $this->assertSame('9:22 AM', $att['clock_in']);
        $this->assertSame('9:57 PM', $att['clock_out']);

        $this->actingAs($hr)->get(route('late-work.index', ['tab' => 'log', 'month' => '2026-11']))
            ->assertStatus(200)
            ->assertSee('Verified')
            ->assertSee('9:22 AM')
            ->assertSee('9:57 PM')
            ->assertSee('Emp #132');
    }

    public function test_per_request_and_tab_refetch_buttons_fetch_clocking_data_according_to_requests(): void
    {
        $dept = Department::firstOrCreate(
            ['name' => 'Creative'],
            ['group' => 'SBU', 'status' => 'active']
        );

        $staff = User::factory()->create([
            'name' => 'Arosh Fernando',
            'email' => 'arosh@test.com',
            'role' => 'Staff',
            'department' => 'Creative',
            'employee_number' => '111',
        ]);

        $otherStaff = User::factory()->create([
            'name' => 'Other User',
            'email' => 'other@test.com',
            'role' => 'Staff',
            'department' => 'Creative',
        ]);

        // Request dated > 30 days ago (2026-10-15)
        $req = LateWorkRequest::create([
            'reference_number' => 'LW-2026-0200',
            'user_id' => $staff->id,
            'department_id' => $dept->id,
            'department_name' => $dept->name,
            'type' => 'late',
            'date' => '2026-10-15',
            'job_number' => 'JOB-777',
            'finish_time' => '21:00',
            'status' => 'pending',
        ]);

        Setting::set('atthub_base_url', 'https://uat.loopsintegrated.co/atthub/api', 'integrations');
        Setting::set('atthub_api_token', 'test_token_refetch', 'integrations');

        Http::fake([
            'https://uat.loopsintegrated.co/atthub/api/attendance*' => Http::response([
                'data' => [
                    [
                        'id' => 9001,
                        'user_id' => '111',
                        'employee_name' => 'Arosh',
                        'punch_state' => 'CHECK IN',
                        'punch_time' => '2026-10-15 09:10:00',
                    ],
                    [
                        'id' => 9002,
                        'user_id' => '111',
                        'employee_name' => 'Arosh',
                        'punch_state' => 'CHECK OUT',
                        'punch_time' => '2026-10-15 21:40:00',
                    ],
                ],
                'meta' => ['total' => 2, 'per_page' => 500, 'current_page' => 1, 'last_page' => 1],
            ], 200),
        ]);

        // Another staff member cannot refetch someone else's request
        $this->actingAs($otherStaff)
            ->post(route('late-work.refetch-attendance', $req))
            ->assertStatus(403);

        // Request owner clicks per-request Refetch button
        $this->actingAs($staff)
            ->post(route('late-work.refetch-attendance', $req), ['tab' => 'mine'])
            ->assertRedirect(route('late-work.index', ['tab' => 'mine']));

        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/atthub/api/attendance')
                && ($request['from'] ?? null) === '2026-10-15'
                && ($request['to'] ?? null) === '2026-10-16'; // includes after-midnight clock-outs
        });

        $att = $req->fresh()->attendance_verification;
        $this->assertSame('verified', $att['status']);
        $this->assertSame('9:10 AM', $att['clock_in']);
        $this->assertSame('9:40 PM', $att['clock_out']);

        // Confirm Refetch buttons render in My Requests
        $this->actingAs($staff)
            ->get(route('late-work.index', ['tab' => 'mine']))
            ->assertStatus(200)
            ->assertSee('Refetch Clocking Data')
            ->assertSee(route('late-work.refetch-attendance', $req));
    }
}
