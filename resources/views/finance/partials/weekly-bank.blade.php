{{-- Bank Deposits & Balances, below its headings. Tables and inline styles so the screen and the PDF share it. --}}
@php
    $money = fn (?float $amount) => $amount === null ? '—' : number_format($amount, 2);
    $number = 'text-align:right; white-space:nowrap; padding:6px 0 6px 8px;';
    $received = collect($bank['rows'])->filter(fn (array $row) => $row['received']);
@endphp

<div style="overflow-x:auto;">
<table data-bank style="width:100%; border-collapse:collapse; font-size:{{ $size }};">
    <tr style="border-bottom:2px solid #1a3c5e; font-weight:bold;">
        <td style="padding:6px 0;">BANKS (GHS)</td>
        <td style="{{ $number }}">BAL B/F</td>
        <td style="{{ $number }}">DEPOSIT</td>
        <td style="{{ $number }}">WITHDRAWAL</td>
        <td style="{{ $number }}">BALANCE</td>
    </tr>
    @foreach($bank['rows'] as $row)
        <tr data-account="{{ $row['code'] }}" style="border-bottom:1px solid #e2e8f0;">
            <td style="padding:6px 0;">{{ $row['name'] }}</td>
            <td style="{{ $number }}">{{ $money($row['bf']) }}</td>
            <td style="{{ $number }}">{{ $money($row['deposit']) }}{{ $row['received'] ? ' *' : '' }}</td>
            <td style="{{ $number }}">{{ $money($row['withdrawal']) }}</td>
            <td style="{{ $number }}">{{ $money($row['balance']) }}</td>
        </tr>
    @endforeach
    <tr data-total style="border-top:2px solid #1a3c5e; border-bottom:3px double #1a3c5e; font-weight:bold;">
        <td style="padding:8px 0;">TOTAL DEPOSITS &amp; BALANCES</td>
        <td style="{{ $number }}">{{ $money($bank['totals']['bf']) }}</td>
        <td style="{{ $number }}">{{ $money($bank['totals']['deposit']) }}</td>
        <td style="{{ $number }}">{{ $money($bank['totals']['withdrawal']) }}</td>
        <td style="{{ $number }}">{{ $money($bank['totals']['balance']) }}</td>
    </tr>
</table>
</div>

@if($received->isNotEmpty() || $bank['loan_withdrawals'])
    <div data-footnotes style="font-size:{{ $size }}; margin-top:8px;">
        @foreach($received as $row)
            @foreach($row['received'] as $part)
                <div>* {{ $row['name'] }}: the deposit includes GHS {{ number_format($part['amount'], 2) }} transferred from {{ $part['from'] }}.</div>
            @endforeach
        @endforeach
        @if($bank['loan_withdrawals'])
            <div data-loan-note>Withdrawal includes loan repayment taken by the credit union.</div>
        @endif
    </div>
@endif

@if($signatures ?? true)
<table data-signatures style="width:100%; border-collapse:collapse; margin-top:30px; font-size:{{ $size }}; font-weight:bold;">
    @foreach(config('weekly_report.bank_page.signatures') as $who)
        <tr>
            <td style="width:45%; padding:22px 8px 2px 0; vertical-align:bottom;">{{ $who }}</td>
            <td style="width:55%; padding:22px 0 2px;"><div style="border-bottom:1px dotted #1e293b; height:14px;"></div></td>
        </tr>
    @endforeach
</table>
@endif
