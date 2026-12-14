@if($req->type === 'weekend' && !$req->is_wfh)
    @php
        $settled = $req->settled_lieu;
        $shortfall = $req->hours_shortfall;
        $attendance = $req->attendance_verification;
    @endphp
    <tr>
        <td style="padding: 6px 0; font-size: 12px; font-weight: 700; color: #5d6375; text-transform: uppercase; vertical-align: top;">Actual Check-in / Out</td>
        <td style="padding: 6px 0; font-size: 14px; color: #1a1e2c;">
            @if($settled)
                {{ $attendance['effective_in'] }} – {{ $attendance['effective_out'] }} ({{ \App\Models\LateWorkRequest::formatHours($settled['worked_hours']) }})
                @if($shortfall)
                    <br><span style="font-size: 12px; font-weight: 700; color: #b3261e;">{{ $shortfall['short_by'] }} short of the {{ $shortfall['requested'] }} requested</span>
                @endif
            @else
                In: {{ $attendance['effective_in'] ?? 'Not recorded yet' }} · Out: {{ $attendance['effective_out'] ?? 'Not recorded yet' }}
            @endif
        </td>
    </tr>
@endif
