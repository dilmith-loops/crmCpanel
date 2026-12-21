<?php

namespace App\Console\Commands;

use App\Models\Holiday;
use App\Models\HolidayType;
use App\Models\Setting;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Pulls the holiday calendar from the HR system (CrewHR GET /api/holidays) into the
 * CRM's holidays table, so the Late Work calendar matches HR.
 *
 * HR is the source of truth for every date it lists. Holidays added manually in the CRM
 * on dates HR does not list are left alone.
 */
class SyncHrHolidaysCommand extends Command
{
    public const SOURCE = 'hr';

    /** Settings key holding the time and outcome of the last sync, shown in Settings. */
    public const LAST_SYNC_KEY = 'hr_holidays_last_sync';

    protected $signature = 'hr:sync-holidays {--year=* : Year(s) to sync; defaults to this year and next}';

    protected $description = 'Sync the holiday calendar from the HR system';

    public function handle(): int
    {
        $baseUrl = rtrim((string) config('services.hr.base_url'), '/');
        if ($baseUrl === '') {
            return $this->failSync('HR_BASE_URL is not configured.');
        }

        $tz = 'Asia/Colombo';
        $years = array_values(array_unique(array_map('intval', (array) $this->option('year'))));
        if (empty($years)) {
            $now = Carbon::now($tz);
            $years = [$now->year, $now->year + 1];
        }

        // Fetch everything first: if any year fails, change nothing.
        $byDate = [];
        foreach ($years as $year) {
            try {
                $response = Http::acceptJson()
                    ->timeout(30)
                    ->get("{$baseUrl}/api/holidays", ['year' => $year])
                    ->throw();
            } catch (\Throwable $e) {
                return $this->failSync("HR holidays API call failed for {$year}: " . $e->getMessage());
            }

            if ($response->json('status') !== 'ok' || !is_array($response->json('data'))) {
                return $this->failSync("HR holidays API returned an unexpected response for {$year}.");
            }

            foreach ($response->json('data') as $item) {
                $date = substr((string) ($item['date'] ?? ''), 0, 10);
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                    continue;
                }
                // HR stores the name in `title`; accept either key.
                $name = trim((string) ($item['name'] ?? $item['title'] ?? '')) ?: 'Holiday';

                // The CRM allows one holiday per date; merge names if HR has several.
                if (isset($byDate[$date])) {
                    if (!in_array($name, $byDate[$date]['names'], true)) {
                        $byDate[$date]['names'][] = $name;
                    }
                    continue;
                }

                $byDate[$date] = [
                    'id' => isset($item['id']) ? (int) $item['id'] : null,
                    'names' => [$name],
                    'type' => $this->resolveTypeCode((string) ($item['type'] ?? '')),
                ];
            }
        }

        $created = 0;
        $updated = 0;
        $removed = 0;

        DB::transaction(function () use ($byDate, $years, &$created, &$updated, &$removed) {
            foreach ($byDate as $date => $h) {
                $attributes = [
                    'name' => Str::limit(implode(' / ', $h['names']), 250, ''),
                    'type' => $h['type'],
                    'external_source' => self::SOURCE,
                    'external_id' => $h['id'],
                ];

                $holiday = Holiday::where('date', $date)->first();
                if (!$holiday) {
                    Holiday::create(['date' => $date] + $attributes);
                    $created++;
                    continue;
                }

                $holiday->fill($attributes);
                if ($holiday->isDirty()) {
                    $holiday->save();
                    $updated++;
                }
            }

            // Remove HR-synced holidays in the synced years that HR no longer lists.
            $removed = Holiday::where('external_source', self::SOURCE)
                ->where(function ($q) use ($years) {
                    foreach ($years as $year) {
                        $q->orWhereBetween('date', ["{$year}-01-01", "{$year}-12-31"]);
                    }
                })
                ->when(!empty($byDate), fn ($q) => $q->whereNotIn('date', array_keys($byDate)))
                ->delete();
        });

        $message = sprintf(
            'HR holiday sync complete for %s: %d created, %d updated, %d removed.',
            implode(', ', $years),
            $created,
            $updated,
            $removed
        );
        $this->recordSync(true, $message);
        $this->info($message);

        return self::SUCCESS;
    }

    protected function failSync(string $message): int
    {
        $this->recordSync(false, $message);
        $this->error($message);

        return self::FAILURE;
    }

    protected function recordSync(bool $ok, string $message): void
    {
        Setting::set(self::LAST_SYNC_KEY, json_encode([
            'at' => now()->toIso8601String(),
            'ok' => $ok,
            'message' => Str::limit($message, 300),
        ]), 'late_work');
    }

    /**
     * Map an HR holiday type (e.g. "Public", "Poya", "Special Leave") to a CRM holiday type
     * code, creating the type if the CRM does not have it yet.
     */
    protected function resolveTypeCode(string $hrType): string
    {
        $hrType = trim($hrType);
        $code = Str::slug($hrType, '_') ?: 'public';

        HolidayType::ensureDefaults();
        if (HolidayType::where('code', $code)->exists()) {
            return $code;
        }

        HolidayType::create([
            'name' => Str::endsWith(Str::lower($hrType), ['holiday', 'leave', 'closure'])
                ? $hrType
                : "{$hrType} Holiday",
            'code' => $code,
            'color' => 'rose',
            'is_system' => false,
        ]);

        return $code;
    }
}
