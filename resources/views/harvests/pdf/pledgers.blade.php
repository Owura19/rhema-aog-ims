<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<style>
    @page { margin: 36px 40px 44px; }
    * { font-family: DejaVu Sans, sans-serif; }
    body { color: #1e293b; font-size: 10px; }
    .letterhead { text-align: center; border-bottom: 3px solid #1a3c5e; padding-bottom: 10px; margin-bottom: 4px; }
    .letterhead h1 { color: #1a3c5e; font-size: 19px; margin: 0; }
    .letterhead .report-title { color: #e8a020; font-size: 13px; font-weight: bold; margin-top: 6px; text-transform: uppercase; letter-spacing: 1px; }
    .meta { text-align: center; color: #64748b; font-size: 9px; margin-bottom: 12px; }
    .meta.filter { font-weight: bold; color: #1a3c5e; margin-top: -6px; }
    .summary { width: 100%; margin-bottom: 14px; border-collapse: collapse; }
    .summary td { text-align: center; padding: 8px; background: #f8fafc; border: 1px solid #e2e8f0; width: 25%; }
    .summary .val { font-size: 14px; font-weight: bold; color: #1a3c5e; }
    .summary .val.green { color: #16a34a; }
    .summary .val.red { color: #dc2626; }
    .summary .lbl { font-size: 8px; color: #64748b; text-transform: uppercase; letter-spacing: 0.5px; margin-top: 3px; }
    table.data { width: 100%; border-collapse: collapse; }
    table.data th { background: #1a3c5e; color: #fff; text-align: left; padding: 6px 8px; font-size: 8.5px; text-transform: uppercase; }
    table.data th.amt, table.data td.amt { text-align: right; }
    table.data th.ctr, table.data td.ctr { text-align: center; }
    table.data td { padding: 4px 8px; border-bottom: 1px solid #e2e8f0; }
    table.data tr { page-break-inside: avoid; }
    table.data tr:nth-child(even) td { background: #f8fafc; }
    .grand td { border-top: 3px double #1a3c5e; background: #f1f5f9; font-weight: bold; color: #1a3c5e; font-size: 11px; }
    .empty { text-align: center; color: #94a3b8; padding: 24px; }
    .footer { position: fixed; bottom: -26px; left: 0; right: 0; text-align: center; color: #94a3b8; font-size: 8px; }
</style>
</head>
<body>
    <div class="letterhead">
        <h1>{{ $churchName }}</h1>
        <div class="report-title">{{ $harvest->name }} — Pledgers</div>
    </div>
    <div class="meta">Generated {{ $generatedAt }}@if($harvest->harvest_date) · Harvest date {{ $harvest->harvest_date->format('M d, Y') }}@endif</div>
    @if($list->isFiltered())
        <div class="meta filter">Filtered by "{{ $list->term() }}" — {{ $list->rows()->count() }} of {{ $list->everyone()->count() }} pledgers. The four boxes below are for the whole campaign.</div>
    @endif

    <table class="summary">
        <tr>
            <td><div class="val">GHS {{ number_format($campaign['target'], 2) }}</div><div class="lbl">Target</div></td>
            <td><div class="val">GHS {{ number_format($campaign['pledged'], 2) }}</div><div class="lbl">Total Pledged</div></td>
            <td><div class="val green">GHS {{ number_format($campaign['collected'], 2) }}</div><div class="lbl">Collected</div></td>
            <td><div class="val red">GHS {{ number_format($campaign['outstanding'], 2) }}</div><div class="lbl">Outstanding</div></td>
        </tr>
    </table>

    <table class="data">
        <thead>
            <tr>
                <th style="width:26px;">#</th>
                <th>Pledger</th>
                <th>Reference</th>
                <th class="amt">Pledged</th>
                <th class="amt">Paid</th>
                <th class="amt">Balance</th>
                <th class="ctr">%</th>
                <th class="ctr">Status</th>
            </tr>
        </thead>
        <tbody>
            @foreach($list->rows() as $i => $row)
            <tr>
                <td>{{ $i + 1 }}</td>
                <td>{{ $row['name'] }}</td>
                <td>{{ $row['reference'] }}</td>
                <td class="amt">{{ number_format($row['pledged'], 2) }}</td>
                <td class="amt">{{ number_format($row['paid'], 2) }}</td>
                <td class="amt">{{ number_format($row['balance'], 2) }}</td>
                <td class="ctr">{{ $row['percent'] }}%</td>
                <td class="ctr">{{ $row['status'] }}</td>
            </tr>
            @endforeach
            @if($list->rows()->isEmpty())
            <tr><td colspan="8" class="empty">No pledgers{{ $list->isFiltered() ? ' match this search' : ' on this campaign yet' }}.</td></tr>
            @endif
            <tr class="grand">
                <td colspan="3">TOTAL ({{ $totals['count'] }} {{ $totals['count'] === 1 ? 'pledger' : 'pledgers' }})</td>
                <td class="amt">{{ number_format($totals['pledged'], 2) }}</td>
                <td class="amt">{{ number_format($totals['paid'], 2) }}</td>
                <td class="amt">{{ number_format($totals['balance'], 2) }}</td>
                <td colspan="2"></td>
            </tr>
        </tbody>
    </table>

    <div class="footer">{{ $churchName }} — {{ $harvest->name }} — Page <script type="text/php">if(isset($pdf)){$pdf->page_text(745,566,"{PAGE_NUM}/{PAGE_COUNT}",null,8,array(0.6,0.6,0.6));}</script></div>
</body>
</html>
