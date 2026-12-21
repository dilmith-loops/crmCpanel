<?php

namespace Tests\Feature;

use App\Models\Holiday;
use App\Models\HolidayType;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SyncHrHolidaysTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Carbon::setTestNow('2026-12-21 08:00:00');
        config(['services.hr.base_url' => 'https://hr.test']);
    }

    private function fakeHr(array $byYear): void
    {
        Http::fake(function (Request $request) use ($byYear) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
            return Http::response(['status' => 'ok', 'data' => $byYear[(int) ($q['year'] ?? 0)] ?? []]);
        });
    }

    public function test_creates_holidays_from_hr_for_this_year_and_next(): void
    {
        $this->fakeHr([
            2026 => [['id' => 1, 'name' => 'Christmas Day', 'date' => '2026-12-25', 'type' => 'Public']],
            2027 => [['id' => 2, 'name' => 'Duruthu Poya', 'date' => '2027-01-03T00:00:00.000000Z', 'type' => 'Poya']],
        ]);

        $this->artisan('hr:sync-holidays')->assertSuccessful();

        $xmas = Holiday::where('date', '2026-12-25')->first();
        $this->assertSame('Christmas Day', $xmas->name);
        $this->assertSame('public', $xmas->type);
        $this->assertSame('hr', $xmas->external_source);

        $poya = Holiday::where('date', '2027-01-03')->first();
        $this->assertSame('poya', $poya->type);
        $this->assertSame('Poya Holiday', HolidayType::where('code', 'poya')->value('name'));
    }

    public function test_updates_changed_holidays_and_removes_ones_hr_dropped_but_keeps_manual_ones(): void
    {
        Holiday::create(['date' => '2026-12-25', 'name' => 'Xmas', 'type' => 'company']);
        Holiday::create(['date' => '2026-12-31', 'name' => 'Old HR day', 'type' => 'public', 'external_source' => 'hr', 'external_id' => 9]);
        Holiday::create(['date' => '2026-12-24', 'name' => 'Office party', 'type' => 'company']);

        $this->fakeHr([
            2026 => [['id' => 1, 'name' => 'Christmas Day', 'date' => '2026-12-25', 'type' => 'Public']],
        ]);

        $this->artisan('hr:sync-holidays')->assertSuccessful();

        $this->assertSame('Christmas Day', Holiday::where('date', '2026-12-25')->value('name'));
        $this->assertFalse(Holiday::where('date', '2026-12-31')->exists());
        $this->assertTrue(Holiday::where('date', '2026-12-24')->exists());
    }

    public function test_changes_nothing_when_hr_is_unreachable(): void
    {
        Holiday::create(['date' => '2026-12-31', 'name' => 'HR day', 'type' => 'public', 'external_source' => 'hr', 'external_id' => 9]);
        Http::fake(['*' => Http::response('down', 500)]);

        $this->artisan('hr:sync-holidays')->assertFailed();

        $this->assertTrue(Holiday::where('date', '2026-12-31')->exists());
    }

    public function test_reads_the_name_from_title_when_hr_sends_that(): void
    {
        $this->fakeHr([2026 => [['id' => 3, 'title' => 'Christmas Day', 'date' => '2026-12-25', 'type' => 'Public']]]);

        $this->artisan('hr:sync-holidays', ['--year' => [2026]])->assertSuccessful();

        $this->assertSame('Christmas Day', Holiday::where('date', '2026-12-25')->value('name'));
    }

    public function test_sync_now_button_runs_the_sync_and_shows_the_result(): void
    {
        $this->fakeHr([2026 => [['id' => 1, 'title' => 'Christmas Day', 'date' => '2026-12-25', 'type' => 'Public']]]);
        $admin = \App\Models\User::factory()->create(['role' => 'IT Admin']);

        $this->actingAs($admin)->post(route('settings.late-work.sync-holidays'))
            ->assertRedirect(route('settings.index', ['section' => 'late-work']))
            ->assertSessionHas('success', fn ($m) => str_contains($m, '1 created'));
        $this->assertSame('Christmas Day', Holiday::where('date', '2026-12-25')->value('name'));

        $this->actingAs($admin)->get(route('settings.index', ['section' => 'late-work']))
            ->assertOk()
            ->assertSee('Holiday calendar from HR')
            ->assertSee('21 Dec 2026, 8:00 AM')
            ->assertSee('1 created');
    }

    public function test_sync_now_reports_a_failure_and_staff_cannot_use_it(): void
    {
        Http::fake(['*' => Http::response(['message' => 'boom'], 500)]);
        $admin = \App\Models\User::factory()->create(['role' => 'IT Admin']);

        $this->actingAs($admin)->post(route('settings.late-work.sync-holidays'))
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'HR holidays API call failed'));
        $this->assertFalse(json_decode(\App\Models\Setting::get('hr_holidays_last_sync'), true)['ok']);

        $staff = \App\Models\User::factory()->create(['role' => 'Staff']);
        $calls = count(Http::recorded());
        $this->actingAs($staff)->post(route('settings.late-work.sync-holidays'));
        $this->assertCount($calls, Http::recorded(), 'Staff must not be able to start a sync.');
    }

    public function test_sync_from_hr_button_on_the_calendar_tab(): void
    {
        $this->fakeHr([2026 => [['id' => 1, 'title' => 'Christmas Day', 'date' => '2026-12-25', 'type' => 'Public']]]);
        $hrAdmin = \App\Models\User::factory()->create(['role' => 'HR Admin']);
        $this->assertTrue($hrAdmin->canManageHolidays());

        $this->actingAs($hrAdmin)->get(route('late-work.index', ['tab' => 'calendar']))
            ->assertOk()->assertSee('Sync from HR')->assertSee('Not synced yet');

        $this->actingAs($hrAdmin)->post(route('late-work.holidays.sync-hr'))
            ->assertRedirect(route('late-work.index', ['tab' => 'calendar']))
            ->assertSessionHas('success', fn ($m) => str_contains($m, '1 created'));
        $this->assertSame('Christmas Day', Holiday::where('date', '2026-12-25')->value('name'));

        $this->actingAs($hrAdmin)->get(route('late-work.index', ['tab' => 'calendar']))
            ->assertOk()->assertSee('Synced from HR')->assertSee('Last synced 21 Dec 2026, 8:00 AM');

        $staff = \App\Models\User::factory()->create(['role' => 'Staff']);
        $calls = count(Http::recorded());
        $this->actingAs($staff)->post(route('late-work.holidays.sync-hr'))->assertSessionHas('error');
        $this->assertCount($calls, Http::recorded());
        $this->actingAs($staff)->get(route('late-work.index'))->assertOk()->assertDontSee('Sync from HR');
    }
}
