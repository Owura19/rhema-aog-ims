{{-- The entries behind one note, with their total when $total is given ($totalLabel: its wording). --}}
<div class="table-wrap">
<table class="table table-cards" style="width:100%; margin:0;">
    <thead>
        <tr><th>Date</th><th>Description</th><th>Voucher no.</th><th>{{ $who }}</th><th style="text-align:right;">Amount (GHS)</th></tr>
    </thead>
    <tbody>
        @foreach($rows as $row)
            <tr data-entry{{ ($row['counted'] ?? true) ? '' : ' data-excluded' }}>
                <td data-label="Date" class="money">{{ \Carbon\Carbon::parse($row['date'])->format('D d M Y') }}</td>
                <td data-label="Description">{{ $row['description'] ?: '—' }}@if(! ($row['counted'] ?? true)) <span data-not-in-totals style="display:inline-block; margin-left:6px; padding:1px 7px; border-radius:10px; background:#fef3c7; color:#92400e; font-size:11px; font-weight:700;">Not in totals</span>@endif</td>
                <td data-label="Voucher no.">{{ $row['paper_voucher_no'] ?? $row['voucher_no'] ?? '—' }}</td>
                <td data-label="{{ $who }}">{{ $row['giver'] ?: '—' }}</td>
                <td data-label="Amount (GHS)" class="money" style="text-align:right;">{{ number_format($row['amount'], 2) }}</td>
            </tr>
        @endforeach
    </tbody>
    @if($total !== null)
        <tfoot>
            <tr style="border-top:2px solid #1a3c5e; font-weight:800;">
                <td colspan="4">{{ $totalLabel ?? 'TOTAL' }}</td>
                <td data-label="Total (GHS)" class="money" style="text-align:right;">{{ number_format($total, 2) }}</td>
            </tr>
        </tfoot>
    @endif
</table>
</div>
