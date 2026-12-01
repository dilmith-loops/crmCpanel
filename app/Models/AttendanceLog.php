<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class AttendanceLog extends Model
{
    use HasFactory;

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
        }

        return null;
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
            $byName = $dayLogs->first(fn (self $log) => self::normalizeName($log->employee_name) === $userNameNorm);
            if ($byName) {
                return $byName;
            }
        }

        return null;
    }
}
