{{-- The Standing panel of a funeral membership. $standing is FuneralStanding::for(). Read-only; no name or phone. --}}
@php
    $s = $standing;
    $month = fn (?string $p) => $p ? \Carbon\Carbon::createFromFormat('!Y-m', $p)->format('M Y') : '—';
    $money = fn ($v) => 'GH₵ '.number_format((float) $v, 2);
    $months = fn (int $n) => $n.' '.($n === 1 ? 'month' : 'months');
    $noRecords = $s['records_to'] === null;
    $verdict = $noRecords ? 'no_records' : $s['verdict'];
    $d = $s['dues'];
    $l = $s['levies'];
    $cut = $d['cutover_month'];
    $cutLabel = substr($cut, 5, 2) === '01' ? substr($cut, 0, 4) : $month($cut);
    $stale = ! $noRecords && \Carbon\Carbon::parse($s['records_to'])->addDays(31)->lt(\Carbon\Carbon::parse($s['as_of']));
    $notice = 'padding:10px 14px; border-radius:8px; font-size:13px; margin-bottom:12px;';
    $label = 'font-size:12px; color:#94a3b8; text-transform:uppercase; font-weight:600;';
@endphp
<div class="card" style="margin-bottom:20px;">
    <div class="card-header">
        <div class="card-title">Standing</div>
        @include('funeral._standing_badge', ['verdict' => $verdict])
    </div>
    <div class="card-body">
        <div style="font-size:12px; color:#94a3b8; margin-bottom:12px;">{{ $s['per_records_to'] }}, as of {{ \Carbon\Carbon::parse($s['as_of'])->format('j M Y') }}</div>

        @if($stale)
            <div style="{{ $notice }} background:#fef3c7; color:#92400e;">These records stop on {{ \Carbon\Carbon::parse($s['records_to'])->format('j M Y') }}, which is more than a month ago. Payments made since then are not counted, so arrears may be overstated.</div>
        @endif

        @if($noRecords)
            <div style="{{ $notice }} background:#f1f5f9; color:#475569;">No funeral records have been imported yet, so there is nothing to work out.</div>
        @elseif($verdict === 'needs_review')
            <div style="{{ $notice }} background:#fef3c7; color:#92400e;">Marked not active but no date of leaving. No dues are counted until a withdrawal date is set.</div>
            @can('manage funeral')
                <div style="margin-bottom:12px;"><a href="#withdraw-form" class="btn-outline btn-sm">Set date left</a> <a href="#reinstate-form" class="btn-outline btn-sm">Actually active</a></div>
            @endcan
        @elseif($verdict === 'start_needed')
            <div style="{{ $notice }} background:#fef3c7; color:#92400e;">No dues start month is on record, so dues cannot be worked out. Nothing is counted for this member.</div>
        @else
            @if($s['withdrawn'])
                <div style="font-size:13px; color:#475569; margin-bottom:12px;">Withdrew {{ $month($s['withdrawal_month']) }}. Arrears are counted up to that month.</div>
            @endif

            @if($verdict === 'good')
                <div style="{{ $notice }} background:#dcfce7; color:#166534;">No unpaid months or levies.</div>
            @endif

            @if($d['months_unpaid'] > 0)
                <div style="{{ $label }} margin-bottom:6px;">Dues owed</div>
                <div style="display:grid; grid-template-columns:repeat(3,1fr); gap:14px; font-size:14px;">
                    <div><div style="{{ $label }}">Before {{ $cutLabel }}</div>{{ $months($d['arrears_before']['months']) }} · {{ $money($d['arrears_before']['amount']) }}</div>
                    <div><div style="{{ $label }}">From {{ $cutLabel }}</div>{{ $months($d['arrears_from']['months']) }} · {{ $money($d['arrears_from']['amount']) }}</div>
                    <div><div style="{{ $label }}">Total owed</div>{{ $months($d['arrears_total']['months']) }} · {{ $money($d['arrears_total']['amount']) }}</div>
                </div>
                <div style="font-size:13px; color:#475569; margin-top:8px;">Oldest unpaid month: {{ $month($d['oldest_unpaid']) }}</div>
            @endif

            @if($d['current_month'])
                <div style="font-size:13px; color:#475569; margin-top:10px;">
                    {{ $month($d['current_month']['period']) }} falls due after {{ \Carbon\Carbon::parse($d['current_month']['due_after'])->format('j M Y') }}:
                    {{ $d['current_month']['paid_in_full'] ? 'paid' : 'not paid yet' }} ({{ $money($d['current_month']['paid']) }} of {{ $money($d['current_month']['owed']) }}).
                </div>
            @endif
            @if($d['paid_through'])
                <div style="font-size:13px; color:#475569; margin-top:6px;">Paid through {{ $month($d['paid_through']) }}@if($d['advance_months'] > 0) · {{ $months($d['advance_months']) }} paid in advance @endif</div>
            @endif

            @if($d['months_unpaid'] > 0)
                <details style="margin-top:14px;">
                    <summary style="cursor:pointer; font-weight:600; font-size:14px; color:#1e293b;">Unpaid months ({{ $d['months_unpaid'] }})</summary>
                    @php $byYear = collect($d['unpaid'])->groupBy(fn ($r) => substr($r['period'], 0, 4)); @endphp
                    <div style="overflow-x:auto;">
                        <table class="table">
                            <thead><tr><th>Month</th><th>Owed</th><th>Paid</th><th>Short</th></tr></thead>
                            <tbody>
                            @foreach($byYear as $year => $rows)
                                <tr><td colspan="4" style="font-weight:700; color:#475569; background:#f8fafc;">{{ $year }} · {{ $months($rows->count()) }}</td></tr>
                                @foreach($rows as $r)
                                    <tr><td>{{ $month($r['period']) }}</td><td>{{ $money($r['owed']) }}</td><td>{{ $money($r['paid']) }}</td><td>{{ $money($r['short']) }}</td></tr>
                                @endforeach
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                </details>
            @endif

            @if(! $l['calculated'])
                <div style="{{ $notice }} background:#fef3c7; color:#92400e; margin-top:14px;">Levies have not been calculated for this member yet, so standing cannot be confirmed. Ask the administrator to run the levy backfill.</div>
            @else
                <div style="font-size:13px; color:#475569; margin-top:12px;">Levies: {{ $l['owed_count'] }} owed, {{ $l['paid_count'] }} paid, {{ $l['unpaid_count'] }} unpaid.</div>
                @if($l['unpaid_count'] > 0)
                    <details style="margin-top:8px;">
                        <summary style="cursor:pointer; font-weight:600; font-size:14px; color:#1e293b;">Unpaid levies ({{ $l['unpaid_count'] }}) · {{ $money($l['unpaid_amount']) }}</summary>
                        <div style="overflow-x:auto;">
                            <table class="table">
                                <thead><tr><th>Funeral</th><th>Recorded</th><th>Levy</th><th>Paid</th><th>Remaining</th></tr></thead>
                                <tbody>
                                @foreach($l['unpaid'] as $r)
                                    <tr><td>{{ $r['name'] }}</td><td>{{ \Carbon\Carbon::parse($r['date'])->format('j M Y') }}</td><td>{{ $money($r['due']) }}</td><td>{{ $money($r['paid']) }}</td><td>{{ $money($r['short']) }}</td></tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>
                    </details>
                @endif
            @endif
        @endif
    </div>
</div>
