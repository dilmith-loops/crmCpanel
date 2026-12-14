<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class AttendanceLog extends Model
{
    use HasFactory;

    /** Raw CHECK OUT punches before this hour belong to the previous day's shift. */
    public const OVERNIGHT_CUTOFF_HOUR = 6;

    protected $fillable = [
        'crm_user_id',
        'attendance_user_id',
        'employee_name',
        'attendance_date',
        'day_type',
        'pr_ab',
        'clock_in',
        'clock_out',
        'clock_in_2',
        'clock_out_2',
        'late_duration',
        'event',
        'webhook_id',
        'sent_at',
        'raw_payload',
    ];

    protected $casts = [
        'sent_at' => 'datetime',
        'raw_payload' => 'array',
    ];

    public function crmUser()
    {
        return $this->belongsTo(User::class, 'crm_user_id');
    }

    /**
     * Normalize an attendance system user_id so "000207" and "207" can match cleanly.
     */
    public static function normalizeAttendanceUserId(?string $value): string
    {
        $trimmed = trim((string) $value);
        if ($trimmed === '') {
            return '';
        }

        if (ctype_digit($trimmed)) {
            $stripped = ltrim($trimmed, '0');
            return $stripped === '' ? '0' : $stripped;
        }

        return strtolower($trimmed);
    }

    /**
     * Normalize a person's name for fallback matching.
     */
    public static function normalizeName(?string $name): string
    {
        return mb_strtolower(preg_replace('/\s+/', ' ', trim((string) $name)));
    }

    /**
     * Determine whether a punch time string represents a recorded punch (not empty or "00:00").
     */
    public static function isValidPunchTime(?string $time): bool
    {
        $t = trim((string) $time);
        if ($t === '' || $t === '-' || $t === '--:--') {
            return false;
        }

        return !in_array($t, ['00:00', '00:00:00', '0:00'], true);
    }

    /**
     * Format a HH:MM punch string for UI display (e.g. "09:30" -> "9:30 AM").
     */
    public static function formatTimeDisplay(?string $time): ?string
    {
        if (!self::isValidPunchTime($time)) {
            return null;
        }

        $ts = strtotime(trim((string) $time));
        if ($ts === false) {
            return trim((string) $time);
        }

        return date('g:i A', $ts);
    }

    /**
     * First valid clock-in punch of the day.
     */
    public function getEffectiveClockInAttribute(): ?string
    {
        if (self::isValidPunchTime($this->clock_in)) {
            return trim((string) $this->clock_in);
        }
        if (self::isValidPunchTime($this->clock_in_2)) {
            return trim((string) $this->clock_in_2);
        }

        return null;
    }

    /**
     * Last valid clock-out punch of the day.
     */
    public function getEffectiveClockOutAttribute(): ?string
    {
        if (self::isValidPunchTime($this->clock_out_2)) {
            return trim((string) $this->clock_out_2);
        }
        if (self::isValidPunchTime($this->clock_out)) {
            return trim((string) $this->clock_out);
        }

        return null;
    }

    /**
     * Check whether the employee was marked absent.
     */
    public function isAbsent(): bool
    {
        $status = strtolower(trim((string) $this->pr_ab));
        return in_array($status, ['ab', 'absent', 'a'], true);
    }

    /**
     * Parse an attendance date from webhook formats such as d/m/Y ("01/10/2026") or Y-m-d.
     */
    public static function parseWebhookDate(?string $rawDate): ?Carbon
    {
        $raw = trim((string) $rawDate);
        if ($raw === '') {
            return null;
        }

        foreach (['d/m/Y', 'Y-m-d', 'd-m-Y', 'm/d/Y'] as $fmt) {
            try {
                $dt = Carbon::createFromFormat($fmt, $raw);
                if ($dt !== false && $dt->format($fmt) === $raw) {
                    return $dt->startOfDay();
                }
            } catch (\Throwable $e) {
                // Try next format
            }
        }

        try {
            return Carbon::parse($raw)->startOfDay();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Resolve the CRM user matching an attendance user_id and/or employee_name.
     */
    public static function resolveCrmUser(?string $attendanceUserId, ?string $employeeName = null): ?User
    {
        $rawId = trim((string) $attendanceUserId);
        $normId = self::normalizeAttendanceUserId($rawId);

        if ($rawId !== '') {
            $exact = User::where('employee_number', $rawId)->first();
            if ($exact) {
                return $exact;
            }

            if ($normId !== '') {
                $candidates = User::whereNotNull('employee_number')
                    ->where('employee_number', '!=', '')
                    ->get();
                foreach ($candidates as $candidate) {
                    if (self::normalizeAttendanceUserId($candidate->employee_number) === $normId) {
                        return $candidate;
                    }
                }
            }
        }

        $normName = self::normalizeName($employeeName);
        if ($normName !== '') {
            $users = User::all();
            foreach ($users as $candidate) {
                if (self::normalizeName($candidate->name) === $normName) {
                    return $candidate;
                }
            }

            // Single-token / first-name match only when unambiguous among CRM users without explicit employee_number
            if (!str_contains($normName, ' ')) {
                $firstMatches = $users->filter(function (User $candidate) use ($normName) {
                    if (!empty($candidate->employee_number)) {
                        return false;
                    }
                    $candidateNorm = self::normalizeName($candidate->name);
                    $firstWord = explode(' ', $candidateNorm)[0] ?? '';
                    return $firstWord === $normName;
                });

                if ($firstMatches->count() === 1) {
                    return $firstMatches->first();
                }
            }
        }

        return null;
    }

    /**
     * Work date and HH:MM a raw punch belongs to. A CHECK OUT before 6 AM closes the previous
     * day's shift; midnight is stored as "24:00" because "00:00" means "no punch".
     *
     * @return array{0: string, 1: string}
     */
    public static function resolvePunchWorkDay(Carbon $punchedAt, ?string $state): array
    {
        $isOut = str_contains(strtoupper((string) $state), 'OUT');
        if ($isOut && $punchedAt->hour < self::OVERNIGHT_CUTOFF_HOUR) {
            $time = $punchedAt->format('H:i');
            return [$punchedAt->copy()->subDay()->format('Y-m-d'), $time === '00:00' ? '24:00' : $time];
        }

        return [$punchedAt->format('Y-m-d'), $punchedAt->format('H:i')];
    }

    /**
     * Whether clock-out $a is later than $b within one shift (01:20 is later than 18:30).
     */
    protected static function isLaterClockOut(string $a, string $b): bool
    {
        $minutes = function (string $time): int {
            [$h, $m] = array_map('intval', explode(':', $time));
            return ($h < self::OVERNIGHT_CUTOFF_HOUR ? $h + 24 : $h) * 60 + $m;
        };

        return $minutes($a) > $minutes($b);
    }

    /**
     * Upsert an AttendanceLog from either a daily-summary webhook row or an AttHub raw punch row.
     */
    public static function upsertFromWebhookRow(
        array $row,
        ?string $event = null,
        ?int $webhookId = null,
        ?Carbon $sentAt = null
    ): ?self {
        $attendanceUserId = trim((string) ($row['user_id'] ?? $row['employee_id'] ?? ''));
        if ($attendanceUserId === '') {
            return null;
        }

        $employeeName = isset($row['employee_name'])
            ? trim((string) $row['employee_name'])
            : (isset($row['name']) ? trim((string) $row['name']) : null);

        $isRawPunch = isset($row['punch_time']) || isset($row['timestamp']) || isset($row['punched_at']) || isset($row['punch_state']);

        if ($isRawPunch) {
            return self::upsertRawPunchRow($attendanceUserId, $employeeName, $row, $event, $webhookId, $sentAt);
        }

        $parsedDate = self::parseWebhookDate($row['date'] ?? null);
        if (!$parsedDate) {
            return null;
        }

        $crmUser = self::resolveCrmUser($attendanceUserId, $employeeName);
        $dateYmd = $parsedDate->format('Y-m-d');

        $attributes = [
            'crm_user_id' => $crmUser?->id,
            'employee_name' => $employeeName,
            'attendance_date' => $dateYmd,
            'day_type' => isset($row['day']) ? trim((string) $row['day']) : null,
            'pr_ab' => isset($row['pr_ab']) ? trim((string) $row['pr_ab']) : null,
            'clock_in' => isset($row['in']) ? self::normalizeTimeHi($row['in']) : null,
            'clock_out' => isset($row['out']) ? self::normalizeTimeHi($row['out']) : null,
            'clock_in_2' => isset($row['in_2']) ? self::normalizeTimeHi($row['in_2']) : null,
            'clock_out_2' => isset($row['out_2']) ? self::normalizeTimeHi($row['out_2']) : null,
            'late_duration' => isset($row['late']) ? trim((string) $row['late']) : null,
            'event' => $event,
            'webhook_id' => $webhookId,
            'sent_at' => $sentAt,
            'raw_payload' => $row,
        ];

        $existing = self::where('attendance_user_id', $attendanceUserId)
            ->whereDate('attendance_date', $dateYmd)
            ->first();

        if ($existing) {
            $existing->update($attributes);
            return $existing;
        }

        return self::create(array_merge([
            'attendance_user_id' => $attendanceUserId,
        ], $attributes));
    }

    /**
     * Upsert a single raw punch row (AttHub format: punch_time + punch_state).
     */
    protected static function upsertRawPunchRow(
        string $attendanceUserId,
        ?string $employeeName,
        array $row,
        ?string $event,
        ?int $webhookId,
        ?Carbon $sentAt
    ): ?self {
        $rawPunchTime = $row['punch_time'] ?? $row['timestamp'] ?? $row['punched_at'] ?? null;
        if (empty($rawPunchTime)) {
            return null;
        }

        try {
            $punchDt = Carbon::parse((string) $rawPunchTime);
        } catch (\Throwable $e) {
            return null;
        }

        $stateRaw = strtoupper(trim((string) ($row['punch_state'] ?? $row['state'] ?? $row['status'] ?? '')));
        [$dateYmd, $timeHi] = self::resolvePunchWorkDay($punchDt, $stateRaw);

        $existing = self::where('attendance_user_id', $attendanceUserId)
            ->whereDate('attendance_date', $dateYmd)
            ->first();

        $crmUser = self::resolveCrmUser($attendanceUserId, $employeeName);

        $direction = 'unknown';
        if (str_contains($stateRaw, 'OUT')) {
            $direction = 'out';
        } elseif (str_contains($stateRaw, 'IN')) {
            $direction = 'in';
        } elseif (!$existing || !self::isValidPunchTime($existing->clock_in)) {
            $direction = 'in';
        } else {
            $direction = 'out';
        }

        $clockIn = $existing?->clock_in;
        $clockOut = $existing?->clock_out;
        $clockIn2 = $existing?->clock_in_2;
        $clockOut2 = $existing?->clock_out_2;

        if ($direction === 'in') {
            if (!self::isValidPunchTime($clockIn)) {
                $clockIn = $timeHi;
            } elseif ($timeHi < $clockIn) {
                $clockIn = $timeHi;
            } elseif (self::isValidPunchTime($clockOut) && $timeHi > $clockOut && !self::isValidPunchTime($clockIn2)) {
                $clockIn2 = $timeHi;
            }
        } else {
            if (!self::isValidPunchTime($clockOut)) {
                $clockOut = $timeHi;
            } elseif (self::isValidPunchTime($clockIn2)) {
                if (!self::isValidPunchTime($clockOut2) || self::isLaterClockOut($timeHi, $clockOut2)) {
                    $clockOut2 = $timeHi;
                }
            } elseif (self::isLaterClockOut($timeHi, $clockOut)) {
                $clockOut = $timeHi;
            }
        }

        $attributes = [
            'crm_user_id' => $crmUser?->id ?? $existing?->crm_user_id,
            'employee_name' => $employeeName ?: $existing?->employee_name,
            'attendance_date' => $dateYmd,
            'day_type' => $existing?->day_type ?: (Carbon::parse($dateYmd)->isWeekend() ? 'Weekend' : 'Working Day'),
            'pr_ab' => $existing?->pr_ab ?: 'Pr',
            'clock_in' => $clockIn,
            'clock_out' => $clockOut,
            'clock_in_2' => $clockIn2,
            'clock_out_2' => $clockOut2,
            'late_duration' => $existing?->late_duration,
            'event' => $event ?: $existing?->event,
            'webhook_id' => $webhookId ?? $existing?->webhook_id,
            'sent_at' => $sentAt ?? $existing?->sent_at,
            'raw_payload' => $row,
        ];

        if ($existing) {
            $existing->update($attributes);
            return $existing;
        }

        return self::create(array_merge([
            'attendance_user_id' => $attendanceUserId,
        ], $attributes));
    }

    /**
     * Aggregate a full day's raw punches (from AttHub API sync) cleanly into an AttendanceLog row.
     */
    public static function syncFromRawPunches(string $attendanceUserId, string $dateYmd, array $punches, ?string $employeeName = null): self
    {
        usort($punches, fn ($a, $b) => strcmp((string) ($a['punch_time'] ?? ''), (string) ($b['punch_time'] ?? '')));

        $inTimes = [];
        $outTimes = [];
        $resolvedName = $employeeName;

        foreach ($punches as $p) {
            if (!$resolvedName && !empty($p['employee_name'])) {
                $resolvedName = trim((string) $p['employee_name']);
            }
            if (empty($p['punch_time'])) {
                continue;
            }
            try {
                $dt = Carbon::parse((string) $p['punch_time']);
            } catch (\Throwable $e) {
                continue;
            }
            $state = strtoupper(trim((string) ($p['punch_state'] ?? '')));
            [, $timeHi] = self::resolvePunchWorkDay($dt, $state);
            if (str_contains($state, 'OUT')) {
                $outTimes[] = $timeHi;
            } elseif (str_contains($state, 'IN')) {
                $inTimes[] = $timeHi;
            } elseif (empty($inTimes)) {
                $inTimes[] = $timeHi;
            } else {
                $outTimes[] = $timeHi;
            }
        }

        $clockIn = $inTimes[0] ?? null;
        $clockIn2 = $inTimes[1] ?? null;
        $clockOut = null;
        $clockOut2 = null;

        if (count($outTimes) === 1) {
            $clockOut = $outTimes[0];
        } elseif (count($outTimes) > 1) {
            $clockOut = $outTimes[0];
            $clockOut2 = end($outTimes) ?: null;
        }

        $crmUser = self::resolveCrmUser($attendanceUserId, $resolvedName);
        $dtDate = Carbon::parse($dateYmd);

        $attributes = [
            'crm_user_id' => $crmUser?->id,
            'employee_name' => $resolvedName,
            'attendance_date' => $dateYmd,
            'day_type' => $dtDate->isWeekend() ? 'Weekend' : 'Working Day',
            'pr_ab' => 'Pr',
            'clock_in' => $clockIn,
            'clock_out' => $clockOut,
            'clock_in_2' => $clockIn2,
            'clock_out_2' => $clockOut2,
            'event' => 'atthub.sync',
            'sent_at' => now(),
            'raw_payload' => $punches,
        ];

        $existing = self::where('attendance_user_id', $attendanceUserId)
            ->whereDate('attendance_date', $dateYmd)
            ->first();

        if ($existing) {
            $existing->update($attributes);
            return $existing;
        }

        return self::create(array_merge([
            'attendance_user_id' => $attendanceUserId,
        ], $attributes));
    }

    /**
     * Normalize HH:MM:SS or HH:MM to HH:MM while keeping "00:00" intact.
     */
    public static function normalizeTimeHi(?string $value): ?string
    {
        $t = trim((string) $value);
        if ($t === '') {
            return null;
        }
        if (preg_match('/^(\d{1,2}):(\d{2})/', $t, $m)) {
            return str_pad($m[1], 2, '0', STR_PAD_LEFT) . ':' . $m[2];
        }
        return $t;
    }

    /**
     * Find the matching AttendanceLog for a single LateWorkRequest.
     */
    public static function findForLateWorkRequest(LateWorkRequest $request): ?self
    {
        if (!$request->date || !$request->user_id) {
            return null;
        }

        $dateStr = $request->date->format('Y-m-d');
        $logs = self::whereDate('attendance_date', $dateStr)->get();

        return self::matchLogForRequest($request, $logs);
    }

    /**
     * Preload matching AttendanceLog records keyed by LateWorkRequest id to avoid N+1 queries.
     *
     * @return array<int, self|null>
     */
    public static function mapForRequests(Collection $requests): array
    {
        $dates = $requests
            ->filter(fn ($r) => $r->date !== null)
            ->map(fn ($r) => $r->date->format('Y-m-d'))
            ->unique()
            ->values()
            ->all();

        if (empty($dates)) {
            return [];
        }

        $logsByDate = self::where(function ($q) use ($dates) {
            foreach ($dates as $d) {
                $q->orWhereDate('attendance_date', $d);
            }
        })
            ->get()
            ->groupBy(fn (self $log) => substr((string) $log->attendance_date, 0, 10));

        $map = [];
        foreach ($requests as $req) {
            $dateStr = $req->date ? $req->date->format('Y-m-d') : null;
            $dayLogs = $dateStr ? ($logsByDate->get($dateStr) ?? collect()) : collect();
            $map[$req->id] = self::matchLogForRequest($req, $dayLogs);
        }

        return $map;
    }

    /**
     * Match a LateWorkRequest against a collection of AttendanceLog rows for that date.
     */
    protected static function matchLogForRequest(LateWorkRequest $request, Collection $dayLogs): ?self
    {
        if ($dayLogs->isEmpty()) {
            return null;
        }

        // 1. Direct CRM user_id link
        $direct = $dayLogs->first(fn (self $log) => $log->crm_user_id && (int) $log->crm_user_id === (int) $request->user_id);
        if ($direct) {
            return $direct;
        }

        $user = $request->user;
        if (!$user) {
            return null;
        }

        // 2. Match via User::employee_number (exact or normalized without leading zeros)
        if (!empty($user->employee_number)) {
            $targetNorm = self::normalizeAttendanceUserId($user->employee_number);
            $byAttendanceId = $dayLogs->first(function (self $log) use ($user, $targetNorm) {
                if (trim((string) $log->attendance_user_id) === trim((string) $user->employee_number)) {
                    return true;
                }
                return $targetNorm !== '' && self::normalizeAttendanceUserId($log->attendance_user_id) === $targetNorm;
            });
            if ($byAttendanceId) {
                return $byAttendanceId;
            }
        }

        // 3. Fallback: match by normalized employee_name only when user has no explicit employee_number
        if (empty($user->employee_number) && !empty($user->name)) {
            $userNameNorm = self::normalizeName($user->name);
            $firstWord = explode(' ', $userNameNorm)[0] ?? '';
            $byName = $dayLogs->first(function (self $log) use ($userNameNorm, $firstWord) {
                $logName = self::normalizeName($log->employee_name);
                if ($logName === '') {
                    return false;
                }
                if ($logName === $userNameNorm) {
                    return true;
                }
                return !str_contains($logName, ' ') && $firstWord !== '' && $logName === $firstWord;
            });
            if ($byName) {
                return $byName;
            }
        }

        return null;
    }
}
