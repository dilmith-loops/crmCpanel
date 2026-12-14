@php
    $att = $lateWorkRequest->attendance_verification;
    $status = $att['status'] ?? 'unavailable';
    $refetchTab = $tab ?? 'mine';

    $boxClasses = match ($status) {
        'verified' => 'bg-emerald-50/80 border-emerald-200 text-emerald-950',
        'unverified' => 'bg-rose-50/80 border-rose-200 text-rose-950',
        default => 'bg-[#F4F5F8] border-[#D9DCE5] text-[#5D6375]',
    };

    $badgeClasses = match ($status) {
        'verified' => 'bg-emerald-600 text-white',
        'unverified' => 'bg-rose-600 text-white',
        default => 'bg-slate-200 text-slate-700',
    };

    $iconClass = match ($status) {
        'verified' => 'fa-check-circle',
        'unverified' => 'fa-times-circle',
        default => 'fa-question-circle',
    };
@endphp

<div class="rounded-lg border px-3 py-2 text-xs {{ $boxClasses }} flex flex-col gap-1.5">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <div class="flex flex-wrap items-center gap-2">
            <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[11px] font-bold {{ $badgeClasses }}">
                <i class="fas {{ $iconClass }} text-[10px]"></i>
                <span>{{ $att['label'] }}</span>
            </span>
            <span class="font-medium">{{ $att['summary'] }}</span>
        </div>

        <div class="flex flex-wrap items-center gap-1.5">
            @if(!empty($lateWorkRequest->user?->employee_number))
                <span class="text-[10px] font-mono font-semibold px-1.5 py-0.5 rounded bg-white/80 border border-black/10 text-[#5D6375]">
                    Emp #{{ $lateWorkRequest->user->employee_number }}
                </span>
            @endif
            @if(!empty($att['pr_ab']))
                <span class="text-[10px] font-bold uppercase px-1.5 py-0.5 rounded bg-white/80 border border-black/10 text-[#1A1E2C]">
                    {{ $att['pr_ab'] }}
                    @if(!empty($att['day_type']))
                        · {{ $att['day_type'] }}
                    @endif
                </span>
            @endif
            <form action="{{ route('late-work.refetch-attendance', $lateWorkRequest) }}" method="POST" class="inline">
                @csrf
                <input type="hidden" name="tab" value="{{ $refetchTab }}">
                @if(!empty($month))
                    <input type="hidden" name="month" value="{{ $month }}">
                @endif
                @if(!empty($dept))
                    <input type="hidden" name="dept" value="{{ $dept }}">
                @endif
                @if(!empty($filterStatus))
                    <input type="hidden" name="status" value="{{ $filterStatus }}">
                @endif
                @if(!empty($type))
                    <input type="hidden" name="type" value="{{ $type }}">
                @endif
                <button type="submit"
                        title="Refetch actual clocking data for {{ $lateWorkRequest->date ? $lateWorkRequest->date->format('d M Y') : 'this request' }}"
                        class="inline-flex items-center gap-1 px-2 py-0.5 rounded-md text-[11px] font-semibold bg-white hover:bg-[#FBEBD2]/60 text-[#1A1E2C] border border-[#D9DCE5] hover:border-[#B86A00] transition cursor-pointer shadow-2xs">
                    <i class="fas fa-sync-alt text-[10px] text-[#B86A00]"></i>
                    <span>Refetch</span>
                </button>
            </form>
        </div>
    </div>

    @if($status !== 'unavailable')
        <div class="flex flex-wrap items-center gap-2 text-[11px]">
            <span class="font-semibold text-[#5D6375]">Actual Clock Times:</span>
            <span class="lw-tag">
                <i class="fas fa-sign-in-alt text-emerald-600 text-[10px]"></i>
                <span>In: <strong>{{ $att['clock_in'] ?? 'Not recorded' }}</strong></span>
            </span>
            <span class="lw-tag">
                <i class="fas fa-sign-out-alt text-rose-600 text-[10px]"></i>
                <span>Out: <strong>{{ $att['clock_out'] ?? 'Not recorded' }}</strong></span>
            </span>
            @if(!empty($att['clock_in_2']) || !empty($att['clock_out_2']))
                <span class="lw-tag">
                    <i class="fas fa-exchange-alt text-[#5D6375] text-[10px]"></i>
                    <span>2nd Shift: <strong>{{ $att['clock_in_2'] ?? '—' }} – {{ $att['clock_out_2'] ?? '—' }}</strong></span>
                </span>
            @endif
            @if(!empty($att['late']))
                <span class="lw-tag warn">
                    <i class="fas fa-hourglass-half text-[10px]"></i>
                    <span>Late: {{ $att['late'] }}</span>
                </span>
            @endif
            @if($lateWorkRequest->status === 'approved' && ($actualLieu = $lateWorkRequest->actual_lieu) && $actualLieu['source'] === 'fingerprint')
                <span class="lw-tag">
                    <i class="fas fa-calendar-check text-[#B86A00] text-[10px]"></i>
                    <span>Lieu by actual hours ({{ $actualLieu['hours'] }}h{{ $actualLieu['worked_hours'] > $actualLieu['hours'] ? ', capped at approved' : '' }}): <strong>{{ $lateWorkRequest->counted_lieu_days }} day(s)</strong></span>
                </span>
            @endif
            @if($lateWorkRequest->status === 'approved' && ($actualReport = $lateWorkRequest->actual_next_day_report))
                <span class="lw-tag">
                    <i class="fas fa-clock text-[#B86A00] text-[10px]"></i>
                    <span>{{ ($recoveryInHours ?? false) ? 'Late work recovery' : 'Next day' }} (by actual clock-out): <strong>{{ \App\Models\LateWorkRequest::recoveryText($actualReport, $recoveryInHours ?? false) }}</strong></span>
                </span>
            @endif
        </div>
    @else
        <div class="text-[11px] text-[#5D6375] flex items-center gap-1.5">
            <i class="fas fa-info-circle text-[10px]"></i>
            <span>No clock-in / clock-out webhook data available for {{ $lateWorkRequest->date ? $lateWorkRequest->date->format('d M Y') : 'this date' }}.</span>
        </div>
    @endif
</div>
