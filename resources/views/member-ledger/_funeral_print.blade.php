{{-- Funeral Board section of the printed Giving Statement. Shown only when $funeral is set; not part of the giving totals. --}}
@if(! empty($funeral))
    <h3>Funeral Board</h3>
    <p style="font-size:11px;color:#64748b;margin-bottom:8px;">Funeral Board: per imported records, to {{ \Carbon\Carbon::parse($funeral['records_to'])->format('j M Y') }}. Not part of the giving totals.</p>
    @foreach($funeral['blocks'] as $block)
        <p style="font-size:13px;font-weight:700;margin:10px 0 4px;">{{ $block['label'] }} (funeral member no. {{ $block['funeral_member_no'] }})</p>
        <p style="font-size:12px;color:#334155;margin-bottom:6px;">
            Dues: {{ $block['dues_count'] }} {{ $block['dues_count'] === 1 ? 'payment' : 'payments' }}, GHS {{ number_format((float) $block['dues_total'], 2) }}{{ $block['periods'] !== '' ? ' ('.$block['periods'].')' : '' }}.
            Levies: {{ $block['levy_count'] }} {{ $block['levy_count'] === 1 ? 'payment' : 'payments' }}, GHS {{ number_format((float) $block['levy_total'], 2) }}{{ $block['events'] ? ' ('.implode(', ', $block['events']).')' : '' }}.
        </p>
        @if($block['rows'])
        <table>
            <thead><tr><th>Date</th><th>Type</th><th>Period or funeral</th><th class="r">Amount (GHS)</th></tr></thead>
            <tbody>
            @foreach($block['rows'] as $row)
                <tr><td>{{ $row['date']->format('M d, Y') }}</td><td>{{ $row['type'] }}</td><td>{{ $row['what'] }}</td><td class="r">{{ number_format((float) $row['amount'], 2) }}</td></tr>
            @endforeach
            </tbody>
        </table>
        @endif
    @endforeach
@endif
