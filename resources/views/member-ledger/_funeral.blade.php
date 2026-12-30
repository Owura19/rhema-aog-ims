{{-- Funeral Board section of the Giving Statement. Read-only; not part of the giving totals. Set only for 'view funeral' holders. --}}
@if(! empty($funeral))
<div class="card" style="margin-top:20px;">
    <div class="card-header"><div class="card-title"><i class="fas fa-dove" style="color:#475569;margin-right:8px;"></i>Funeral Board</div></div>
    <div class="card-body">
        <div style="font-size:12px; color:#64748b; margin-bottom:14px;">
            Funeral Board: per imported records, to {{ \Carbon\Carbon::parse($funeral['records_to'])->format('j M Y') }}. Not part of the giving totals.
            Dates are the dates payments were entered.
        </div>
        @foreach($funeral['blocks'] as $block)
            <div style="{{ ! $loop->first ? 'border-top:1px solid #e2e8f0; padding-top:14px; margin-top:14px;' : '' }}">
                <div style="font-weight:600; color:#1e293b; margin-bottom:8px;">{{ $block['label'] }} <span style="font-weight:400; color:#64748b;">· funeral member no. {{ $block['funeral_member_no'] }}</span></div>
                <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(260px,1fr)); gap:14px; font-size:14px;">
                    <div>
                        <div style="font-size:12px; color:#94a3b8; text-transform:uppercase; font-weight:600;">Funeral dues</div>
                        {{ $block['dues_count'] }} {{ $block['dues_count'] === 1 ? 'payment' : 'payments' }} · GH₵ {{ number_format((float) $block['dues_total'], 2) }}
                        @if($block['periods'] !== '')<div style="font-size:13px; color:#64748b;">Periods paid: {{ $block['periods'] }}</div>@endif
                    </div>
                    <div>
                        <div style="font-size:12px; color:#94a3b8; text-transform:uppercase; font-weight:600;">Funeral levies</div>
                        {{ $block['levy_count'] }} {{ $block['levy_count'] === 1 ? 'payment' : 'payments' }} · GH₵ {{ number_format((float) $block['levy_total'], 2) }}
                        @if($block['events'])<div style="font-size:13px; color:#64748b;">{{ implode(', ', $block['events']) }}</div>@endif
                    </div>
                </div>
                @if($block['rows'])
                <div style="overflow-x:auto; margin-top:10px;">
                    <table class="table">
                        <thead><tr><th>Date</th><th>Type</th><th>Period or funeral</th><th style="text-align:right;">Amount</th></tr></thead>
                        <tbody>
                        @foreach($block['rows'] as $row)
                            <tr><td>{{ $row['date']->format('M d, Y') }}</td><td>{{ $row['type'] }}</td><td>{{ $row['what'] }}</td><td style="text-align:right;">{{ number_format((float) $row['amount'], 2) }}</td></tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                @else
                    <div style="font-size:13px; color:#94a3b8; margin-top:8px;">No funeral payments in this period.</div>
                @endif
            </div>
        @endforeach
    </div>
</div>
@endif
