<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An approved late work request that was deleted or is no longer approved.
 */
class LateWorkCancellation extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'work_date' => 'date',
        'cancelled_at' => 'datetime',
    ];

    public static function record(LateWorkRequest $request, string $reason): void
    {
        $user = User::find($request->user_id);

        self::updateOrCreate(['request_id' => $request->id], [
            'reference_number' => $request->reference_number,
            'record_type' => $request->isWeekendOrHolidayWork() ? 'lieu_leave' : 'late_work_recovery',
            'reason' => $reason,
            'work_date' => $request->date?->toDateString(),
            'employee_id' => $request->user_id,
            'employee_number' => $user?->employee_number,
            'employee_name' => $user?->name,
            'employee_email' => $user?->email,
            'cancelled_at' => now(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [
            'request_id' => $this->request_id,
            'reference_number' => $this->reference_number,
            'record_type' => $this->record_type,
            'reason' => $this->reason,
            'work_date' => $this->work_date?->toDateString(),
            'cancelled_at' => $this->cancelled_at->toIso8601String(),
            'employee' => [
                'id' => $this->employee_id,
                'employee_number' => $this->employee_number,
                'name' => $this->employee_name,
                'email' => $this->employee_email,
            ],
        ];
    }
}
