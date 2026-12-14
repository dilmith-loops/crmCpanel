<?php

namespace App\Services;

use App\Models\AttendanceLog;
use App\Models\LateWorkRequest;
use App\Models\Setting;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class AttHubService
{
    public function getBaseUrl(): string
    {
        $url = Setting::get('atthub_base_url') ?: config('services.atthub.base_url', 'https://uat.loopsintegrated.co/atthub/api');
        $url = rtrim(trim((string) $url), '/');

        // Strip accidental endpoint suffixes if user pasted full /employees or /attendance URL
        $url = preg_replace('#/(employees|attendance)$#i', '', $url) ?: $url;

        return rtrim($url, '/');
    }

    public function getToken(): ?string
    {
        $token = Setting::get('atthub_api_token') ?: config('services.atthub.token');
        $token = trim((string) $token);
        return $token !== '' ? $token : null;
    }

    public function isConfigured(): bool
    {
        $base = $this->getBaseUrl();
        return !empty($base) && !str_contains($base, 'attendance-webhook') && !empty($this->getToken());
    }

    /**
     * Fetch employees list from AttHub (/employees).
     *
     * @return array{success: bool, employees: array<int, array<string, mixed>>, message?: string}
     */
    public function fetchEmployees(): array
    {
        $token = $this->getToken();
        if (!$token) {
            return ['success' => false, 'employees' => [], 'message' => 'AttHub API token is not configured.'];
        }

        try {
            $employees = [];
            $page = 1;
            $maxPages = 10;

            do {
                $response = Http::withToken($token)
                    ->acceptJson()
                    ->timeout(15)
                    ->retry(2, 300, null, false)
                    ->get($this->getBaseUrl() . '/employees', [
                        'page' => $page,
                        'per_page' => 200,
                    ]);

                if (!$response->successful()) {
                    return [
                        'success' => false,
                        'employees' => [],
                        'message' => $this->formatApiError('employees', $response, ['page' => $page]),
                    ];
                }

                $json = $response->json();
                $rows = is_array($json['data'] ?? null) ? $json['data'] : [];
                $employees = array_merge($employees, $rows);

                $lastPage = (int) ($json['meta']['last_page'] ?? 1);
                $page++;
            } while ($page <= $lastPage && $page <= $maxPages);

            return ['success' => true, 'employees' => $employees];
        } catch (\Throwable $e) {
            Log::warning('AttHub fetchEmployees failed: ' . $e->getMessage());
            return ['success' => false, 'employees' => [], 'message' => $e->getMessage()];
        }
    }

    /**
     * Match AttHub employees to CRM users lacking an employee_number when the name match is unambiguous.
     *
     * @return array{success: bool, total_remote: int, linked_users: int, message: string}
     */
    public function syncEmployees(): array
    {
        $res = $this->fetchEmployees();
        if (!$res['success']) {
            return [
                'success' => false,
                'total_remote' => 0,
                'linked_users' => 0,
                'message' => $res['message'] ?? 'Failed to fetch employees from AttHub.',
            ];
        }

        $remoteEmployees = $res['employees'];
        $users = User::all();
        $linkedCount = 0;

        foreach ($remoteEmployees as $emp) {
            $remoteId = trim((string) ($emp['user_id'] ?? ''));
            $remoteName = trim((string) ($emp['name'] ?? ''));
            if ($remoteId === '' || $remoteName === '') {
                continue;
            }

            // Skip if any CRM user already owns this employee_number
            $alreadyOwned = $users->first(function (User $u) use ($remoteId) {
                return !empty($u->employee_number)
                    && AttendanceLog::normalizeAttendanceUserId($u->employee_number) === AttendanceLog::normalizeAttendanceUserId($remoteId);
            });
            if ($alreadyOwned) {
                continue;
            }

            $matchedUser = AttendanceLog::resolveCrmUser($remoteId, $remoteName);
            if ($matchedUser && empty($matchedUser->employee_number)) {
                $matchedUser->employee_number = $remoteId;
                $matchedUser->save();
                $linkedCount++;
            }
        }

        return [
            'success' => true,
            'total_remote' => count($remoteEmployees),
            'linked_users' => $linkedCount,
            'message' => "Fetched " . count($remoteEmployees) . " AttHub employees; mapped {$linkedCount} user(s).",
        ];
    }

    /**
     * Fetch and aggregate raw punches from AttHub (/attendance) for a date range.
     *
     * @return array{success: bool, raw_punches: int, days_synced: int, message: string}
     */
    public function syncAttendance(string $fromDate, string $toDate, ?string $attendanceUserId = null): array
    {
        $token = $this->getToken();
        if (!$token) {
            return [
                'success' => false,
                'raw_punches' => 0,
                'days_synced' => 0,
                'message' => 'AttHub API token is not configured.',
            ];
        }

        try {
            $allPunches = [];
            $page = 1;
            $maxPages = 50;
            // Include the following morning so after-midnight clock-outs on the last day are found.
            $fetchTo = Carbon::parse($toDate)->addDay()->format('Y-m-d');

            do {
                $query = [
                    'from' => $fromDate,
                    'to' => $fetchTo,
                    'per_page' => 200,
                    'page' => $page,
                ];
                if (!empty($attendanceUserId)) {
                    $query['user_id'] = $attendanceUserId;
                }

                $response = Http::withToken($token)
                    ->acceptJson()
                    ->timeout(20)
                    ->retry(2, 300, null, false)
                    ->get($this->getBaseUrl() . '/attendance', $query);

                if (!$response->successful()) {
                    return [
                        'success' => false,
                        'raw_punches' => 0,
                        'days_synced' => 0,
                        'message' => $this->formatApiError('attendance', $response, $query),
                    ];
                }

                $json = $response->json();
                $rows = is_array($json['data'] ?? null) ? $json['data'] : [];
                $allPunches = array_merge($allPunches, $rows);

                $lastPage = (int) ($json['meta']['last_page'] ?? 1);
                $page++;
            } while ($page <= $lastPage && $page <= $maxPages);

            // Group raw punches by (attendance_user_id, work date), keeping only the requested dates
            $grouped = [];
            foreach ($allPunches as $punch) {
                $uid = trim((string) ($punch['user_id'] ?? ''));
                $rawTime = $punch['punch_time'] ?? null;
                if ($uid === '' || empty($rawTime)) {
                    continue;
                }
                try {
                    [$dateYmd] = AttendanceLog::resolvePunchWorkDay(Carbon::parse((string) $rawTime), $punch['punch_state'] ?? null);
                } catch (\Throwable $e) {
                    continue;
                }
                if ($dateYmd < $fromDate || $dateYmd > $toDate) {
                    continue;
                }
                $grouped[$uid . '|' . $dateYmd][] = $punch;
            }

            $daysSynced = 0;
            $syncedDates = [];
            foreach ($grouped as $key => $punches) {
                [$uid, $dateYmd] = explode('|', $key, 2);
                AttendanceLog::syncFromRawPunches($uid, $dateYmd, $punches);
                $syncedDates[$dateYmd] = $dateYmd;
                $daysSynced++;
            }

            app(LateWorkReportTimeService::class)->processDates($syncedDates);

            return [
                'success' => true,
                'raw_punches' => count($allPunches),
                'days_synced' => $daysSynced,
                'message' => "Synced {$daysSynced} daily attendance record(s) from " . count($allPunches) . " punch(es).",
            ];
        } catch (\Throwable $e) {
            Log::warning('AttHub syncAttendance failed: ' . $e->getMessage());
            return [
                'success' => false,
                'raw_punches' => 0,
                'days_synced' => 0,
                'message' => $e->getMessage(),
            ];
        }
    }

    /**
     * Automatically fetch missing attendance dates for a collection of LateWorkRequest records
     * (throttled briefly per date window to keep page loads fast).
     */
    public function syncMissingForRequests(Collection $requests, array $existingMap): bool
    {
        if (!$this->isConfigured() || $requests->isEmpty()) {
            return false;
        }

        $missingDates = $requests
            ->filter(fn ($r) => $r->date !== null && empty($existingMap[$r->id]))
            ->map(fn ($r) => $r->date->format('Y-m-d'))
            ->unique()
            ->sort()
            ->values();

        if ($missingDates->isEmpty()) {
            return false;
        }

        $fromDate = $missingDates->first();
        $toDate = $missingDates->last();
        $cacheKey = 'atthub_auto_sync_' . md5($fromDate . '_' . $toDate);

        if (Cache::has($cacheKey)) {
            return false;
        }

        // Throttle automatic background syncs to once every 5 minutes per date range
        Cache::put($cacheKey, true, now()->addMinutes(5));

        $result = $this->syncAttendance($fromDate, $toDate);
        return (bool) ($result['success'] && ($result['days_synced'] ?? 0) > 0);
    }

    /**
     * Refetch clocking data from AttHub specifically for a single LateWorkRequest's date and user.
     *
     * @return array{success: bool, message: string, verification?: array<string, mixed>}
     */
    public function syncForLateWorkRequest(LateWorkRequest $lateWorkRequest): array
    {
        if (!$this->isConfigured()) {
            return [
                'success' => false,
                'message' => 'AttHub API token is not configured. Please add it in Settings → Webhook.',
            ];
        }

        if (!$lateWorkRequest->date) {
            return [
                'success' => false,
                'message' => 'This request does not have a valid late work date.',
            ];
        }

        $lateWorkRequest->loadMissing('user');
        if ($lateWorkRequest->user && empty($lateWorkRequest->user->employee_number)) {
            $this->syncEmployees();
            $lateWorkRequest->load('user');
        }

        $dateYmd = $lateWorkRequest->date->format('Y-m-d');
        $syncResult = $this->syncAttendance($dateYmd, $dateYmd);
        if (!$syncResult['success']) {
            return [
                'success' => false,
                'message' => $syncResult['message'] ?? 'Failed to fetch clocking data from AttHub.',
            ];
        }

        $matchedLog = AttendanceLog::findForLateWorkRequest($lateWorkRequest);
        $lateWorkRequest->setAttendanceLog($matchedLog);
        $verification = $lateWorkRequest->attendance_verification;

        return [
            'success' => true,
            'message' => "Refetched {$lateWorkRequest->reference_number} ({$dateYmd}): {$verification['label']} — {$verification['summary']}",
            'verification' => $verification,
        ];
    }

    /**
     * Refetch clocking data from AttHub according to the exact dates of the given LateWorkRequest collection.
     *
     * @return array{success: bool, raw_punches: int, days_synced: int, linked_users: int, message: string}
     */
    public function syncForRequests(Collection $requests): array
    {
        if (!$this->isConfigured()) {
            return [
                'success' => false,
                'raw_punches' => 0,
                'days_synced' => 0,
                'linked_users' => 0,
                'message' => 'AttHub API token is not configured. Please add it in Settings → Webhook.',
            ];
        }

        $empResult = $this->syncEmployees();
        $linkedUsers = (int) ($empResult['linked_users'] ?? 0);

        $dates = $requests
            ->filter(fn ($r) => $r->date !== null)
            ->map(fn ($r) => $r->date->format('Y-m-d'))
            ->unique()
            ->sort()
            ->values();

        if ($dates->isEmpty()) {
            return [
                'success' => true,
                'raw_punches' => 0,
                'days_synced' => 0,
                'linked_users' => $linkedUsers,
                'message' => 'No late work request dates found to refetch.',
            ];
        }

        $first = Carbon::parse($dates->first());
        $last = Carbon::parse($dates->last());

        $totalRawPunches = 0;
        $totalDaysSynced = 0;

        // If all request dates fall within a 45-day window, fetch in one range query; otherwise fetch per unique date
        if ($first->diffInDays($last) <= 45) {
            $res = $this->syncAttendance($first->format('Y-m-d'), $last->format('Y-m-d'));
            if (!$res['success']) {
                return [
                    'success' => false,
                    'raw_punches' => 0,
                    'days_synced' => 0,
                    'linked_users' => $linkedUsers,
                    'message' => $res['message'],
                ];
            }
            $totalRawPunches = (int) ($res['raw_punches'] ?? 0);
            $totalDaysSynced = (int) ($res['days_synced'] ?? 0);
        } else {
            foreach ($dates as $dateStr) {
                $res = $this->syncAttendance($dateStr, $dateStr);
                if (!$res['success']) {
                    return [
                        'success' => false,
                        'raw_punches' => $totalRawPunches,
                        'days_synced' => $totalDaysSynced,
                        'linked_users' => $linkedUsers,
                        'message' => $res['message'],
                    ];
                }
                $totalRawPunches += (int) ($res['raw_punches'] ?? 0);
                $totalDaysSynced += (int) ($res['days_synced'] ?? 0);
            }
        }

        return [
            'success' => true,
            'raw_punches' => $totalRawPunches,
            'days_synced' => $totalDaysSynced,
            'linked_users' => $linkedUsers,
            'message' => "Refetched {$totalDaysSynced} attendance day(s) ({$totalRawPunches} punch(es)) across " . $dates->count() . " request date(s)"
                . ($linkedUsers > 0 ? " and mapped {$linkedUsers} employee ID(s)." : '.'),
        ];
    }

    /**
     * Log failed AttHub API response details and return a concise, actionable error message.
     */
    protected function formatApiError(string $endpointLabel, \Illuminate\Http\Client\Response $response, array $context = []): string
    {
        $status = $response->status();
        $body = $response->body();
        $jsonMessage = null;

        try {
            $json = $response->json();
            if (is_array($json) && !empty($json['message'])) {
                $jsonMessage = trim((string) $json['message']);
            }
        } catch (\Throwable $e) {
            $jsonMessage = null;
        }

        Log::warning("AttHub {$endpointLabel} API error (HTTP {$status})", [
            'status' => $status,
            'context' => $context,
            'body' => mb_substr((string) $body, 0, 1000),
        ]);

        $msg = "AttHub {$endpointLabel} API returned HTTP {$status}";
        if ($jsonMessage) {
            $msg .= ': ' . mb_substr($jsonMessage, 0, 160);
        }

        return $msg;
    }
}
