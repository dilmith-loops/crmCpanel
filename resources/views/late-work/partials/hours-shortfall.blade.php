@php $shortfall = $lateWorkRequest->hours_shortfall; @endphp
@if($shortfall)
    <div class="bg-rose-50 border border-rose-200 rounded-lg p-3 text-xs text-rose-900 space-y-1">
        <div class="font-bold flex items-center gap-1.5">
            <i class="fas fa-exclamation-triangle text-rose-600"></i>
            <span>Employee did not complete the requested hours</span>
        </div>
        <p>
            Clocked <strong>{{ $shortfall['clock_in'] }} – {{ $shortfall['clock_out'] }}</strong> ({{ $shortfall['worked'] }}),
            which is <strong>{{ $shortfall['short_by'] }} short</strong> of the {{ $shortfall['requested'] }} requested.
        </p>
        <p>If you approve, lieu leave will be <strong>{{ $shortfall['lieu'] }}</strong>{{ $shortfall['requested_lieu'] !== $shortfall['lieu'] ? ' instead of ' . $shortfall['requested_lieu'] : '' }}.</p>
    </div>
@endif
