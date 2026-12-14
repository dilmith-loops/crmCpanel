<?php

namespace App\Models;

use App\Services\LateWorkReportTimeService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class LateWorkRequest extends Model
{
    use HasFactory;

    protected $fillable = [
        'reference_number',
        'user_id',
        'department_id',
        'department_name',
        'hod_id',
        'type',
        'date',
        'is_holiday',
        'is_wfh',
        'job_number',
        'job_label',
        'reason',
        'start_time',
        'finish_time',
        'meal',
        'taxi',
        'lieu',
        'next_day',
        'status',
        'decided_by',
        'decided_at',
        'hod_note',
        'reappeal_notes',
        'reappealed_at',
        'reappeal_count',
        'is_after_3pm',
        'report_notified_key',
        'report_notified_at',
        'recovery_webhook_key',
        'recovery_webhook_at',
        'lieu_webhook_key',
        'lieu_webhook_at',
    ];

    protected $casts = [
        'date' => 'date',
        'is_holiday' => 'boolean',
        'is_wfh' => 'boolean',
        'meal' => 'boolean',
        'taxi' => 'boolean',
        'is_after_3pm' => 'boolean',
        'decided_at' => 'datetime',
        'reappealed_at' => 'datetime',
        'reappeal_count' => 'integer',
        'report_notified_at' => 'datetime',
        'recovery_webhook_at' => 'datetime',
        'lieu_webhook_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // A request moved to another person or night needs a fresh email and recovery webhook.
        static::updating(function (self $request) {
            if ($request->isDirty(['user_id', 'date', 'type'])) {
                $request->report_notified_key = null;
                $request->report_notified_at = null;
                $request->recovery_webhook_key = null;
                $request->recovery_webhook_at = null;
                $request->lieu_webhook_key = null;
                $request->lieu_webhook_at = null;
            }
        });

        // Tell HR when something it may already have credited no longer stands.
        static::updated(function (self $request) {
            if (!$request->wasChanged('status')) {
                return;
            }
            if ($request->status === 'approved') {
                LateWorkCancellation::where('request_id', $request->id)->delete();
            } elseif ($request->getOriginal('status') === 'approved') {
                LateWorkCancellation::record($request, $request->status);
            }
        });

        static::deleted(function (self $request) {
            if ($request->status === 'approved') {
                LateWorkCancellation::record($request, 'deleted');
            }
        });
    }

    /**
     * Transient preloaded attendance log to avoid N+1 queries.
     */
    protected ?AttendanceLog $preloadedAttendanceLog = null;
    protected bool $hasPreloadedAttendanceLog = false;

    public function setAttendanceLog(?AttendanceLog $log): void
    {
        $this->preloadedAttendanceLog = $log;
        $this->hasPreloadedAttendanceLog = true;
    }

    public function getMatchedAttendanceLogAttribute(): ?AttendanceLog
    {
        if ($this->hasPreloadedAttendanceLog) {
            return $this->preloadedAttendanceLog;
        }

        $log = AttendanceLog::findForLateWorkRequest($this);
        $this->setAttendanceLog($log);

        return $log;
    }

    /**
     * Compare this late work request against actual attendance clock-in/clock-out times.
     *
     * @return array<string, mixed>
     */
    public function getAttendanceVerificationAttribute(): array
    {
        $log = $this->matched_attendance_log;

        if (!$log) {
            return [
                'status' => 'unavailable',
                'verified' => null,
                'label' => 'Data Not Available',
                'summary' => $this->is_wfh
                    ? 'Attendance data is not available (WFH)'
                    : 'Attendance data is not available',
                'log' => null,
                'clock_in' => null,
                'clock_out' => null,
                'clock_in_2' => null,
                'clock_out_2' => null,
                'effective_in' => null,
                'effective_out' => null,
                'late' => null,
                'pr_ab' => null,
                'day_type' => null,
            ];
        }

        $in1 = AttendanceLog::formatTimeDisplay($log->clock_in);
        $out1 = AttendanceLog::formatTimeDisplay($log->clock_out);
        $in2 = AttendanceLog::formatTimeDisplay($log->clock_in_2);
        $out2 = AttendanceLog::formatTimeDisplay($log->clock_out_2);

        $effectiveInRaw = $log->effective_clock_in;
        $effectiveOutRaw = $log->effective_clock_out;
        $effectiveInFormatted = AttendanceLog::formatTimeDisplay($effectiveInRaw);
        $effectiveOutFormatted = AttendanceLog::formatTimeDisplay($effectiveOutRaw);
        $lateDisplay = AttendanceLog::isValidPunchTime($log->late_duration) ? trim((string) $log->late_duration) : null;

        $base = [
            'log' => $log,
            'clock_in' => $in1,
            'clock_out' => $out1,
            'clock_in_2' => $in2,
            'clock_out_2' => $out2,
            'effective_in' => $effectiveInFormatted,
            'effective_out' => $effectiveOutFormatted,
            'late' => $lateDisplay,
            'pr_ab' => $log->pr_ab,
            'day_type' => $log->day_type,
        ];

        if ($log->isAbsent() && !$effectiveInRaw && !$effectiveOutRaw) {
            return $base + [
                'status' => 'unverified',
                'verified' => false,
                'label' => 'Not Verified',
                'summary' => 'Marked Absent (Ab) in attendance log',
            ];
        }

        if (!$effectiveOutRaw) {
            return $base + [
                'status' => 'unverified',
                'verified' => false,
                'label' => 'Not Verified',
                'summary' => $effectiveInFormatted
                    ? "Clocked in at {$effectiveInFormatted}, but clock-out punch is missing"
                    : 'Clock-in / clock-out times not recorded',
            ];
        }

        $inMin = $effectiveInRaw ? self::parseClockTimeMinutes($effectiveInRaw, false, null) : null;
        $outMin = self::parseClockTimeMinutes($effectiveOutRaw, false, $inMin);

        if ($outMin === null) {
            return $base + [
                'status' => 'unavailable',
                'verified' => null,
                'label' => 'Data Not Available',
                'summary' => 'Attendance clock-out time could not be parsed',
            ];
        }

        $reqFinishFormatted = $this->finish_time ? date('g:i A', strtotime($this->finish_time)) : '';
        $reqStartFormatted = $this->start_time ? date('g:i A', strtotime($this->start_time)) : '';

        if ($this->type === 'late') {
            $reqFinishMin = $this->finish_time ? self::parseClockTimeMinutes($this->finish_time, true, null) : null;
            if ($reqFinishMin === null) {
                return $base + [
                    'status' => 'unavailable',
                    'verified' => null,
                    'label' => 'Data Not Available',
                    'summary' => 'Requested finish time missing',
                ];
            }

            if ($outMin >= $reqFinishMin) {
                return $base + [
                    'status' => 'verified',
                    'verified' => true,
                    'label' => 'Verified',
                    'summary' => "Clocked out at {$effectiveOutFormatted} (meets requested {$reqFinishFormatted})",
                ];
            }

            $diff = $reqFinishMin - $outMin;
            $diffHours = intdiv($diff, 60);
            $diffMins = $diff % 60;
            $diffText = trim(($diffHours > 0 ? "{$diffHours}h " : '') . ($diffMins > 0 ? "{$diffMins}m" : ''));

            return $base + [
                'status' => 'unverified',
                'verified' => false,
                'label' => 'Not Verified',
                'summary' => "Clocked out at {$effectiveOutFormatted} ({$diffText} earlier than requested {$reqFinishFormatted})",
            ];
        }

        // Weekend / Public Holiday verification
        if ($inMin === null) {
            return $base + [
                'status' => 'unverified',
                'verified' => false,
                'label' => 'Not Verified',
                'summary' => "Clock-in punch missing (clocked out at {$effectiveOutFormatted})",
            ];
        }

        $reqStartMin = $this->start_time ? self::parseClockTimeMinutes($this->start_time, false, null) : null;
        $reqFinishMin = $this->finish_time ? self::parseClockTimeMinutes($this->finish_time, false, $reqStartMin) : null;

        if ($reqStartMin === null || $reqFinishMin === null) {
            return $base + [
                'status' => 'unavailable',
                'verified' => null,
                'label' => 'Data Not Available',
                'summary' => 'Requested shift times missing',
            ];
        }

        $reqDuration = $reqFinishMin - $reqStartMin;
        $actualDuration = $outMin - $inMin;

        if ($outMin >= $reqFinishMin && ($inMin <= $reqStartMin || $actualDuration >= $reqDuration)) {
            return $base + [
                'status' => 'verified',
                'verified' => true,
                'label' => 'Verified',
                'summary' => "Clocked {$effectiveInFormatted} – {$effectiveOutFormatted} (meets requested {$reqStartFormatted} – {$reqFinishFormatted})",
            ];
        }

        return $base + [
            'status' => 'unverified',
            'verified' => false,
            'label' => 'Not Verified',
            'summary' => "Clocked {$effectiveInFormatted} – {$effectiveOutFormatted} (requested {$reqStartFormatted} – {$reqFinishFormatted})",
        ];
    }

    /**
     * Next-day reporting policy applied to the actual clock-out instead of the requested
     * finish time, whether or not they left early. Null unless this is weekday late work
     * with both in and out punches.
     *
     * @return array{key: string, label: string, policy: string}|null
     */
    public function getActualNextDayReportAttribute(): ?array
    {
        if ($this->type !== 'late' || !($minutes = $this->actualPunchMinutes())) {
            return null;
        }

        // Punches are 24-hour, so a same-day 10:00 is morning, not the form's "10 PM" shorthand.
        return self::calculateNextDayReport(
            $minutes[1] < 12 * 60 ? null : $this->matched_attendance_log->effective_clock_out
        );
    }

    /**
     * Lieu leave earned from the actual fingerprint hours (first in to last out, breaks
     * included), capped at what was approved for the day. Work from home has no
     * fingerprints, so it keeps the approved entitlement.
     *
     * @return array{code: string|null, hours: float|null, worked_hours: float|null, approved_hours: float|null, source: string}|null null until the hours are known
     */
    public function getActualLieuAttribute(): ?array
    {
        if ($this->type !== 'weekend' && !($this->is_holiday && $this->lieu)) {
            return null;
        }

        if ($this->is_wfh) {
            return ['code' => $this->lieu, 'hours' => $this->calculated_duration_hours, 'worked_hours' => null, 'approved_hours' => $this->calculated_duration_hours, 'source' => 'requested_hours'];
        }

        if (!($minutes = $this->actualPunchMinutes())) {
            return null;
        }

        $worked = round(($minutes[1] - $minutes[0]) / 60, 2);

        // Requests on the same day share one set of punches, so they share one cap too.
        $sameDay = self::where('user_id', $this->user_id)
            ->whereKeyNot($this->id)
            ->where('status', 'approved')
            ->where('type', 'weekend')
            ->where('is_wfh', false)
            ->whereDate('date', $this->date->format('Y-m-d'))
            ->get();
        $approved = self::combinedApprovedHours($sameDay->push($this));

        $hours = $approved === null ? $worked : min($worked, $approved);
        $code = self::calculateLieuFromDuration($hours);

        // A lone request also respects an entitlement an admin set lower than its hours.
        if ($sameDay->count() === 1 && self::lieuDaysFor($this->lieu) < self::lieuDaysFor($code)) {
            $code = $this->lieu;
        }

        return ['code' => $code, 'hours' => $hours, 'worked_hours' => $worked, 'approved_hours' => $approved, 'source' => 'fingerprint'];
    }

    /**
     * actual_lieu from fingerprints, once the shift's punches are final. Null while someone
     * may still be at work or on a break, and for work from home.
     *
     * @return array<string, mixed>|null
     */
    public function getSettledLieuAttribute(): ?array
    {
        $actual = $this->actual_lieu;
        if (!$actual || $actual['source'] !== 'fingerprint') {
            return null;
        }

        $final = $this->attendance_verification['verified'] === true
            || now()->gte(LateWorkReportTimeService::shiftOver($this));

        return $final ? $actual : null;
    }

    /**
     * Display details when the actual fingerprint hours fall short of those requested.
     *
     * @return array<string, string>|null
     */
    public function getHoursShortfallAttribute(): ?array
    {
        $settled = $this->settled_lieu;
        if (!$settled || $settled['approved_hours'] === null || $settled['worked_hours'] >= $settled['approved_hours']) {
            return null;
        }

        $attendance = $this->attendance_verification;

        return [
            'clock_in' => $attendance['effective_in'],
            'clock_out' => $attendance['effective_out'],
            'worked' => self::formatHours($settled['worked_hours']),
            'requested' => self::formatHours($settled['approved_hours']),
            'short_by' => self::formatHours($settled['approved_hours'] - $settled['worked_hours']),
            'lieu' => self::lieuLabelFor($settled['code']) ?? 'None',
            'requested_lieu' => $this->lieu_label ?? 'None',
        ];
    }

    /**
     * Lieu leave wording for emails: the actual entitlement, or the requested one marked as pending.
     */
    public function getLieuEmailTextAttribute(): ?string
    {
        if ($settled = $this->settled_lieu) {
            return self::lieuLabelFor($settled['code']) ?? 'None - under 4 hours counted';
        }
        if (!$this->lieu) {
            return null;
        }

        return $this->lieu_label . ($this->is_wfh ? '' : ' - to be confirmed from fingerprint times');
    }

    /**
     * Format decimal hours as "7h 59m".
     */
    public static function formatHours(float $hours): string
    {
        $minutes = (int) round($hours * 60);

        return trim((intdiv($minutes, 60) ? intdiv($minutes, 60) . 'h ' : '') . ($minutes % 60 ? ($minutes % 60) . 'm' : '')) ?: '0m';
    }

    /**
     * Total approved hours across requests, counting overlapping times once.
     *
     * @param iterable<self> $requests
     */
    protected static function combinedApprovedHours(iterable $requests): ?float
    {
        $spans = [];
        foreach ($requests as $request) {
            $hours = $request->calculated_duration_hours;
            $start = $request->start_time ? self::parseClockTimeMinutes($request->start_time) : null;
            if ($hours !== null && $start !== null) {
                $spans[] = [$start, $start + (int) round($hours * 60)];
            }
        }
        if (!$spans) {
            return null;
        }

        sort($spans);
        $total = 0;
        $coveredTo = 0;
        foreach ($spans as [$start, $end]) {
            $total += max(0, $end - max($start, $coveredTo));
            $coveredTo = max($coveredTo, $end);
        }

        return round($total / 60, 2);
    }

    /**
     * Lieu days for totals: actual fingerprint hours once known, otherwise the requested estimate.
     */
    public function getCountedLieuDaysAttribute(): float
    {
        $actual = $this->actual_lieu;

        return $actual ? self::lieuDaysFor($actual['code']) : $this->lieu_days;
    }

    /**
     * Actual first-in and last-out as minutes from the start of the work date.
     *
     * @return array{0: int, 1: int}|null null when either punch is missing or unusable
     */
    protected function actualPunchMinutes(): ?array
    {
        $log = $this->matched_attendance_log;
        $in = $log?->effective_clock_in;
        $out = $log?->effective_clock_out;
        if (!$in || !$out || !$this->date) {
            return null;
        }

        $inMin = self::parseClockTimeMinutes($in);
        $outMin = self::parseClockTimeMinutes($out, false, $inMin);
        if ($inMin === null || $outMin === null || $outMin < $inMin) {
            return null;
        }

        // An out punch before the day's clock-in reads as next morning; ignore it until then.
        if ($this->date->copy()->startOfDay()->addMinutes($outMin)->isFuture()) {
            return null;
        }

        return [$inMin, $outMin];
    }

    /**
     * Parse an HH:MM string into minutes from 00:00, optionally handling late-night after-midnight rollovers.
     */
    protected static function parseClockTimeMinutes(string $time, bool $normalizeLateWork12h = false, ?int $referenceInMinutes = null): ?int
    {
        $parts = explode(':', trim($time));
        if (count($parts) < 2 || !is_numeric($parts[0]) || !is_numeric($parts[1])) {
            return null;
        }

        $h = (int) $parts[0];
        $m = (int) $parts[1];

        if ($normalizeLateWork12h) {
            if ($h >= 9 && $h <= 11) {
                $h += 12;
            }
            if ($h <= 8) {
                $h += 24;
            }
            return $h * 60 + $m;
        }

        $mins = $h * 60 + $m;
        if ($referenceInMinutes !== null && $mins < $referenceInMinutes && $h <= 8) {
            $mins += 24 * 60;
        }

        return $mins;
    }

    /**
     * Determine whether this request is for weekend or public holiday work.
     */
    public function isWeekendOrHolidayWork(): bool
    {
        return $this->type === 'weekend' || (bool) $this->is_holiday;
    }

    /**
     * Calculate worked duration in hours from start and finish HH:MM strings.
     */
    public static function calculateDurationHours(?string $startTime, ?string $finishTime): ?float
    {
        if (empty($startTime) || empty($finishTime)) {
            return null;
        }

        $startParts = explode(':', $startTime);
        $finishParts = explode(':', $finishTime);
        $startMins = ((int) ($startParts[0] ?? 0)) * 60 + ((int) ($startParts[1] ?? 0));
        $finishMins = ((int) ($finishParts[0] ?? 0)) * 60 + ((int) ($finishParts[1] ?? 0));
        $diffMins = $finishMins - $startMins;
        if ($diffMins < 0) {
            $diffMins += 24 * 60;
        }

        return round($diffMins / 60, 2);
    }

    /**
     * Determine lieu leave code from worked duration hours.
     */
    public static function calculateLieuFromDuration(?float $hours): ?string
    {
        if ($hours === null || $hours < 4.0) {
            return null;
        }
        if ($hours < 8.0) {
            return 'half';
        }
        if ($hours < 12.0) {
            return 'full';
        }

        return 'one_and_half';
    }

    /**
     * Worked duration in hours for this request when start and finish times exist.
     */
    public function getCalculatedDurationHoursAttribute(): ?float
    {
        return self::calculateDurationHours($this->start_time, $this->finish_time);
    }

    /**
     * Get the policy entitlement string shown when calculating lieu leave.
     */
    public function getLieuEntitledTextAttribute(): ?string
    {
        return match ($this->lieu) {
            'half' => 'Entitled: Half Day Leave (0.5 day)',
            'full' => 'Entitled: Full Day Leave (1.0 day)',
            'one_and_half' => 'Entitled: 1 Day & Half Day Leave (1.5 days)',
            default => null,
        };
    }

    /**
     * Get a human-readable label for lieu leave entitlement.
     */
    public function getLieuLabelAttribute(): ?string
    {
        return self::lieuLabelFor($this->lieu);
    }

    public static function lieuLabelFor(?string $code): ?string
    {
        if (!$code) {
            return null;
        }
        return match ($code) {
            'half' => 'Half day (0.5)',
            'full' => 'Full day (1.0)',
            'one_and_half' => '1.5 days',
            default => ucfirst($code),
        };
    }

    /**
     * Get numeric days earned for lieu leave.
     */
    public function getLieuDaysAttribute(): float
    {
        return self::lieuDaysFor($this->lieu);
    }

    public static function lieuDaysFor(?string $code): float
    {
        return match ($code) {
            'half' => 0.5,
            'full' => 1.0,
            'one_and_half' => 1.5,
            default => 0.0,
        };
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function department()
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    public function hod()
    {
        return $this->belongsTo(User::class, 'hod_id');
    }

    public function decidedBy()
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function pettyCashRequest()
    {
        return $this->hasOne(PettyCashRequest::class, 'late_work_request_id');
    }

    /**
     * Get an array of individual job numbers when multiple are stored.
     */
    public function getJobNumbersAttribute(): array
    {
        if (empty($this->job_number)) {
            return [];
        }
        return array_values(array_filter(array_map('trim', explode(',', $this->job_number))));
    }

    /**
     * Get an array of individual job labels when multiple are stored.
     */
    public function getJobLabelsAttribute(): array
    {
        if (empty($this->job_label)) {
            return [];
        }
        return array_values(array_filter(array_map('trim', explode(';', $this->job_label))));
    }

    /**
     * Get an array of individual job items: each having 'number' and 'label'.
     * Pairs job number at index i with job label at index i so each job is displayed one by one down.
     *
     * @return array<int, array{number: string, label: string|null}>
     */
    public function getJobItemsAttribute(): array
    {
        $numbers = $this->job_numbers;
        $labels = $this->job_labels;

        if (empty($numbers)) {
            if (!empty($this->job_label)) {
                return [['number' => '', 'label' => trim($this->job_label)]];
            }
            return [];
        }

        if (count($numbers) === 1 && !empty($this->job_label)) {
            return [[
                'number' => $numbers[0],
                'label' => trim($this->job_label),
            ]];
        }

        $items = [];
        foreach ($numbers as $i => $no) {
            $items[] = [
                'number' => $no,
                'label' => isset($labels[$i]) && trim($labels[$i]) !== '' ? trim($labels[$i]) : null,
            ];
        }
        return $items;
    }

    /**
     * Generate reference number like LW-2026-0001
     */
    public static function generateReferenceNumber(): string
    {
        $year = date('Y');
        $last = self::whereYear('created_at', $year)->orderBy('id', 'desc')->first();
        $sequence = $last ? (((int) substr($last->reference_number, -4)) + 1) : 1;

        // HR may hold the numbers of deleted requests, so never hand one out again.
        $cancelled = LateWorkCancellation::where('reference_number', 'like', "LW-{$year}-%")->max('reference_number');
        if ($cancelled) {
            $sequence = max($sequence, ((int) substr($cancelled, -4)) + 1);
        }

        return 'LW-' . $year . '-' . str_pad($sequence, 4, '0', STR_PAD_LEFT);
    }

    /** Default hours per policy bracket: against the 9.00 a.m. start, a 4-hour half day and an 8-hour day. */
    public const DEFAULT_RECOVERY_HOURS = ['10am' => 1, '11am' => 2, 'half' => 4, 'full' => 8];

    /**
     * Hours each policy bracket earns, as edited in Settings.
     *
     * @return array<string, int|float>
     */
    public static function recoveryHours(): array
    {
        $saved = json_decode((string) Setting::get('late_work_recovery_hours', ''), true);
        $hours = array_merge(
            self::DEFAULT_RECOVERY_HOURS,
            array_intersect_key(is_array($saved) ? $saved : [], self::DEFAULT_RECOVERY_HOURS)
        );

        // Whole hours stay integers in the HR payload.
        return ['normal' => 0] + array_map(fn ($h) => (float) $h == (int) $h ? (int) $h : (float) $h, $hours);
    }

    /**
     * Settings toggle: express weekday late work as recovery hours instead of a reporting time.
     */
    public static function recoveryInHours(): bool
    {
        return filter_var(Setting::get('late_work_recovery_in_hours', false), FILTER_VALIDATE_BOOLEAN);
    }

    public static function recoveryHoursLabel(string $key): string
    {
        return self::recoveryLabels()[$key] ?? 'None';
    }

    /**
     * @return array<string, string> e.g. "None", "30 minutes", "1 hr", "1.5 hrs"
     */
    public static function recoveryLabels(): array
    {
        return array_map(fn ($h) => match (true) {
            $h == 0 => 'None',
            $h < 1 => round($h * 60) . ' minutes',
            default => $h . ($h == 1 ? ' hr' : ' hrs'),
        }, self::recoveryHours());
    }

    /**
     * What a policy bracket earns, in the format chosen in Settings ("2 hrs" or "11:00 AM").
     *
     * @param array{key: string, label: string, policy: string} $report
     */
    public static function recoveryText(array $report, ?bool $inHours = null): string
    {
        return ($inHours ?? self::recoveryInHours()) ? self::recoveryHoursLabel($report['key']) : $report['label'];
    }

    /**
     * Weekday Late Work Policy: Time to report to work based on sign out time.
     *
     * Official Policy Table:
     * - Between 9.00 p.m. - 10.30 p.m.   => 10.00 a.m.
     * - Between 10.31 p.m. – 12.00 p.m.  => 11.00 a.m. (12.00 midnight / 00:00 / 24:00)
     * - Between 12.01 – 3.00 a.m.        => Half day off
     * - Beyond 3.00 a.m.                 => Full day off
     * - Before 9.00 p.m.                 => 9.00 a.m. (regular reporting time)
     */
    public static function calculateNextDayReport(?string $finish): array
    {
        if (!$finish) {
            return ['key' => 'normal', 'label' => '9:00 AM', 'policy' => 'Prior to 9.00 p.m.'];
        }
        $parts = explode(':', $finish);
        $h = (int)($parts[0] ?? 0);
        $m = (int)($parts[1] ?? 0);

        // If time was entered as 12-hour format without PM (09:00 to 11:59):
        if ($h >= 9 && $h <= 11) {
            $h += 12; // 09:00 -> 21:00, 10:00 -> 22:00, 11:00 -> 23:00
        }

        $totalMinutes = $h * 60 + $m;

        // Morning hours after midnight up to 8:00 AM (00:00 to 08:00)
        if ($h <= 8) {
            if ($totalMinutes === 0) {
                // 12.00 Midnight (00:00)
                return ['key' => '11am', 'label' => '11:00 AM', 'policy' => 'Between 10.31 p.m. – 12.00 p.m.'];
            }
            if ($totalMinutes <= 180) { // Up to 03:00 AM (00:01 - 03:00)
                return ['key' => 'half', 'label' => 'Half day off', 'policy' => 'Between 12.01 – 3.00 a.m.'];
            }
            // Beyond 03:00 AM up to 08:00 AM
            return ['key' => 'full', 'label' => 'Full day off', 'policy' => 'Beyond 3.00 a.m.'];
        }

        // Before 9:00 PM (20:00 to 20:59 or earlier)
        if ($totalMinutes < 21 * 60) {
            return ['key' => 'normal', 'label' => '9:00 AM', 'policy' => 'Prior to 9.00 p.m.'];
        }

        // Between 9:00 PM and 10:30 PM (21:00 to 22:30)
        if ($totalMinutes <= 22 * 60 + 30) {
            return ['key' => '10am', 'label' => '10:00 AM', 'policy' => 'Between 9.00 p.m. - 10.30 p.m.'];
        }

        // Between 10:31 PM and 12:00 Midnight (22:31 to 23:59 or 24:00)
        return ['key' => '11am', 'label' => '11:00 AM', 'policy' => 'Between 10.31 p.m. – 12.00 p.m.'];
    }

    /**
     * Compute meal submission deadline:
     * - Weekday: 3:00 PM same day
     * - Weekend/Holiday: 3:00 PM on previous working day
     */
    public static function mealDeadline(string $type, $date): Carbon
    {
        $d = Carbon::parse($date)->startOfDay();
        if ($type === 'weekend') {
            do {
                $d->subDay();
            } while ($d->isWeekend());
        }
        return $d->setHour(15)->setMinute(0)->setSecond(0);
    }

    /**
     * Check if a request was submitted after 3 PM deadline.
     */
    public static function isPastMealDeadline(string $type, $date, $submissionTime = null): bool
    {
        $now = $submissionTime ? Carbon::parse($submissionTime) : Carbon::now();
        $deadline = self::mealDeadline($type, $date);
        return $now->greaterThan($deadline);
    }

    /**
     * Check if current user is authorized to approve/decline this request.
     */
    public function canApprove(?User $user): bool
    {
        if (!$user) {
            return false;
        }

        // HR Admin, Management, IT Admin, Finance Admin, Super Admin can approve & decline
        if ($user->isHRAdmin() || $user->isManagement() || $user->hasAdminPrivileges()) {
            return true;
        }

        // Specifically assigned HOD
        if ($this->hod_id && (int)$this->hod_id === (int)$user->id) {
            return true;
        }

        // Requester's direct supervisor/HOD
        if ($this->user && (int)$this->user->supervisor_id === (int)$user->id) {
            return true;
        }

        // Department HOD
        if ($this->department && $this->department->isHod($user)) {
            return true;
        }

        // Fallback: User is role 'HOD' in same department
        if ($user->role === 'HOD' && $this->department_name && strcasecmp($user->department, $this->department_name) === 0) {
            return true;
        }

        return false;
    }

    /**
     * Check if staff member can withdraw their request.
     */
    public function canWithdraw(?User $user): bool
    {
        if (!$user) {
            return false;
        }
        return $this->status === 'pending' && (int)$this->user_id === (int)$user->id;
    }

    /**
     * Check if user can re-appeal this request.
     */
    public function canReappeal(?User $user): bool
    {
        if (!$user) {
            return false;
        }
        return $this->status === 'declined' && ((int)$this->user_id === (int)$user->id || $user->hasAdminPrivileges());
    }

    /**
     * Check if user is authorized to edit this request.
     * Strictly permitted for IT Admin and Finance Admin (including Super Admin).
     */
    public function canEdit(?User $user): bool
    {
        return $user && $user->canEditDeleteLateWork();
    }

    /**
     * Check if user is authorized to delete this request.
     * Strictly permitted for IT Admin and Finance Admin (including Super Admin).
     */
    public function canDelete(?User $user): bool
    {
        return $user && $user->canEditDeleteLateWork();
    }

    /**
     * Data array prepared for Edit Modal.
     */
    public function toEditArray(): array
    {
        return [
            'id' => $this->id,
            'ref' => $this->reference_number,
            'user_id' => $this->user_id,
            'user_name' => $this->user ? $this->user->name : 'Staff',
            'department_id' => $this->department_id,
            'department_name' => $this->department_name,
            'hod_id' => $this->hod_id,
            'type' => $this->type,
            'date' => $this->date ? $this->date->format('Y-m-d') : '',
            'date_display' => $this->date ? $this->date->format('D, d M Y') : '',
            'is_holiday' => (bool)$this->is_holiday,
            'is_wfh' => (bool)$this->is_wfh,
            'job_numbers' => $this->job_numbers,
            'job_number' => $this->job_number ?? '',
            'job_label' => $this->job_label ?? '',
            'start_time' => $this->start_time ? substr($this->start_time, 0, 5) : '',
            'finish_time' => $this->finish_time ? substr($this->finish_time, 0, 5) : '',
            'meal' => (bool)$this->meal,
            'taxi' => (bool)$this->taxi,
            'lieu' => $this->lieu ?? '',
            'next_day' => $this->next_day ?? '',
            'reason' => $this->reason ?? '',
            'status' => $this->status,
            'hod_note' => $this->hod_note ?? '',
        ];
    }

    /**
     * Count pending requests waiting for a user to approve.
     */
    public static function pendingForUser(?User $user): int
    {
        if (!$user) {
            return 0;
        }

        $query = self::where('status', 'pending');

        if ($user->hasAdminPrivileges() || $user->isHRAdmin() || $user->isManagement()) {
            return $query->count();
        }

        return $query->get()->filter(fn($req) => $req->canApprove($user))->count();
    }

    /**
     * Get list of HR Admin recipient emails and users.
     *
     * @return array<string> list of emails
     */
    public static function getHRAdminEmails(): array
    {
        $emails = [];

        // 1. All users with HR Admin role
        $hrUsers = User::where('role', 'HR Admin')->get();
        foreach ($hrUsers as $u) {
            if (!empty($u->email) && filter_var($u->email, FILTER_VALIDATE_EMAIL)) {
                $emails[] = strtolower(trim($u->email));
            }
        }

        // 2. Settings table override or addition
        $settingEmails = Setting::get('hr_admin_notification_emails');
        if (!empty($settingEmails)) {
            $parts = preg_split('/[\r\n,;]+/', (string)$settingEmails);
            foreach ($parts as $p) {
                $p = trim($p);
                if (filter_var($p, FILTER_VALIDATE_EMAIL)) {
                    $emails[] = strtolower($p);
                }
            }
        }

        // 3. Environment variable fallback
        $envEmails = env('HR_ADMIN_NOTIFICATION_EMAILS');
        if (!empty($envEmails)) {
            $parts = preg_split('/[\r\n,;]+/', (string)$envEmails);
            foreach ($parts as $p) {
                $p = trim($p);
                if (filter_var($p, FILTER_VALIDATE_EMAIL)) {
                    $emails[] = strtolower($p);
                }
            }
        }

        return array_values(array_unique($emails));
    }
}
