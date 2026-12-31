{{-- A verdict badge. $verdict: good | arrears | start_needed | needs_review | levies_not_calculated | no_records --}}
@php
    $badge = [
        'good'                  => ['In good standing',       '#dcfce7', '#166534'],
        'arrears'               => ['In arrears',             '#fee2e2', '#991b1b'],
        'start_needed'          => ['Start month needed',     '#fef3c7', '#92400e'],
        'needs_review'          => ['Needs review',           '#fef3c7', '#92400e'],
        'levies_not_calculated' => ['Levies not calculated',  '#fef3c7', '#92400e'],
        'no_records'            => ['No records yet',         '#f1f5f9', '#475569'],
    ][$verdict] ?? ['—', '#f1f5f9', '#475569'];
@endphp
<span style="display:inline-block; padding:3px 10px; border-radius:999px; font-size:12px; font-weight:700; background:{{ $badge[1] }}; color:{{ $badge[2] }};">{{ $badge[0] }}</span>
