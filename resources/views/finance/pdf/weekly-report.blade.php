<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<title>Weekly Report — {{ $title }}</title>
<style>
    @page { margin: 36px 40px 52px; }
    * { font-family: DejaVu Sans, sans-serif; }
    /* 12px is the smallest text of the printed report; headings are larger. */
    body { color: #1e293b; font-size: 12px; margin: 0; }
    .page + .page { page-break-before: always; }
    table { width: 100%; border-collapse: collapse; font-size: 12px; }
    tr { page-break-inside: avoid; }
    .amt { text-align: right; white-space: nowrap; }
    .returns td, .returns th { padding: 3px 0; }
    .returns th { text-align: left; }
    .returns th.amt { text-align: right; }
    .returns .line td { border-bottom: 1px solid #e2e8f0; }
    .returns .section td { font-weight: bold; padding-top: 10px; }
    .returns .total td { font-weight: bold; border-top: 2px solid #1a3c5e; }
    .returns .balance td { font-weight: bold; border-top: 3px double #1a3c5e; border-bottom: 3px double #1a3c5e; padding: 7px 0; }
    /* A short note is kept whole, so its total is never alone on a page. */
    .note.together { page-break-inside: avoid; }
    .note-title { font-size: 14px; font-weight: bold; color: #1a3c5e; text-transform: uppercase; margin: 14px 0 4px; page-break-after: avoid; }
    .parts td { padding: 3px 0; }
    .entries { table-layout: fixed; }
    .entries th { text-align: left; background: #f1f5f9; padding: 4px; }
    .entries td { padding: 3px 4px; border-bottom: 1px solid #e2e8f0; vertical-align: top; word-wrap: break-word; }
    .entries tr.total { page-break-before: avoid; }
    .entries .total td { font-weight: bold; border-top: 2px solid #1a3c5e; }
</style>
</head>
<body>
@php($money = fn (float $amount) => number_format($amount, 2))

@php($headings = ['headingSize' => '17px', 'titleSize' => '15px'])

{{-- Cover Note, Bank Deposits & Balances, Analysis, Weekly Returns, Notes. --}}
<div class="page">
    @include('finance.partials.weekly-headings', ['page' => 'cover'] + $headings)
    @include('finance.partials.weekly-cover', ['sectionSize' => '18px'])
</div>

<div class="page">
    @include('finance.partials.weekly-headings', ['page' => 'bank'] + $headings)
    @include('finance.partials.weekly-bank', ['size' => '12px'])
</div>

<div class="page">
    @include('finance.partials.weekly-analysis', ['size' => '12px', 'sectionSize' => '13px', 'headingSize' => '15px'])
</div>

<div class="page">
    @include('finance.partials.weekly-headings', ['page' => 'returns'] + $headings)

    <table class="returns">
        <tr><th></th><th style="width:70px;">NOTES</th><th class="amt" style="width:120px;">GHS</th></tr>
        @foreach(['receipts' => ['RECEIPTS', 'TOTAL RECEIPTS', 'total_receipts'], 'payments' => ['PAYMENTS', 'TOTAL PAYMENTS', 'total_payments']] as $side => [$heading, $totalLabel, $totalKey])
            <tr class="section"><td colspan="3">{{ $heading }}</td></tr>
            @forelse($report[$side] as $line)
                <tr class="line"><td>{{ $line['label'] }}</td><td>{{ $line['note'] }}</td><td class="amt">{{ $money($line['amount']) }}</td></tr>
            @empty
                <tr class="line"><td colspan="3">No {{ $side }} in this period.</td></tr>
            @endforelse
            <tr class="total"><td colspan="2">{{ $totalLabel }}</td><td class="amt">{{ $money($report[$totalKey]) }}</td></tr>
        @endforeach
        <tr class="balance"><td colspan="2">CASH &amp; CASH EQUIVALENT</td><td class="amt">{{ $money($report['balance']) }}</td></tr>
    </table>
</div>

<div class="page">
    @include('finance.partials.weekly-headings', ['page' => 'notes'] + $headings)

    @foreach(['receipts' => 'Giver', 'payments' => 'Paid to'] as $side => $who)
        @foreach($report[$side] as $line)
            {{-- A long note runs across pages; its last entry then travels with the TOTAL. --}}
            @php($short = count($line['rows']) <= 10 || $line['key'] === 'tithes')
            <div class="note{{ $short ? ' together' : '' }}">
            <div class="note-title">{{ $line['note'] }} &nbsp;{{ $line['label'] }}</div>

            @if($line['key'] === 'tithes')
                {{-- As in the workbook: the split and the total, with no list of who gave. --}}
                <table class="parts">
                    <tr><td>80%</td><td class="amt">{{ $money($report['tithe']['eighty']) }}</td></tr>
                    <tr><td>20%</td><td class="amt">{{ $money($report['tithe']['twenty']) }}</td></tr>
                    <tr><td style="font-weight:bold; border-top:2px solid #1a3c5e;">TOTAL</td><td class="amt" style="font-weight:bold; border-top:2px solid #1a3c5e;">{{ $money($report['tithe']['total']) }}</td></tr>
                </table>
            @else
                @if($line['breakdown'])
                    <table class="parts" style="margin-bottom:5px;">
                        @foreach($line['breakdown'] as $part)
                            <tr><td>{{ $part['account_name'] }}</td><td class="amt">{{ $money($part['amount']) }}</td></tr>
                        @endforeach
                    </table>
                @endif
                <table class="entries">
                    <thead>
                        <tr>
                            <th style="width:18%;">Date</th>
                            <th style="width:28%;">Description</th>
                            <th style="width:15%;">Voucher no.</th>
                            <th style="width:21%;">{{ $who }}</th>
                            <th class="amt" style="width:18%; text-align:right;">Amount (GHS)</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($line['rows'] as $row)
                            @if(! $short && $loop->last)
                                </tbody>
                                <tbody style="page-break-inside:avoid;">
                            @endif
                            <tr>
                                <td>{{ \Carbon\Carbon::parse($row['date'])->format('D d M Y') }}</td>
                                <td>{{ $row['description'] ?: '—' }}@if(! ($row['counted'] ?? true)) <span style="font-size:8px; font-weight:bold; color:#92400e;">[Not in totals]</span>@endif</td>
                                <td>{{ $row['paper_voucher_no'] ?? $row['voucher_no'] ?? '—' }}</td>
                                <td>{{ $row['giver'] ?: '—' }}</td>
                                <td class="amt">{{ $money($row['amount']) }}</td>
                            </tr>
                        @endforeach
                        {{-- A body row, so it is not repeated at the foot of every page. --}}
                        <tr class="total"><td colspan="4">{{ \App\Services\WeeklyReport\WeeklyReport::totalLabel($line) }}</td><td class="amt">{{ $money($line['amount']) }}</td></tr>
                    </tbody>
                </table>
            @endif
            </div>
        @endforeach
    @endforeach

    @if(! $report['receipts'] && ! $report['payments'])
        <p style="text-align:center;">No entries in this period, so there are no notes.</p>
    @endif
</div>
</body>
</html>
