<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<style>
    @page { margin: 36px 40px 44px; }
    * { font-family: DejaVu Sans, sans-serif; }
    body { color: #1e293b; font-size: 12px; }
    .letterhead { text-align: center; border-bottom: 3px solid #1a3c5e; padding-bottom: 10px; margin-bottom: 4px; }
    .letterhead h1 { color: #1a3c5e; font-size: 19px; margin: 0; }
    .letterhead .report-title { color: #e8a020; font-size: 13px; font-weight: bold; margin-top: 6px; text-transform: uppercase; letter-spacing: 1px; }
    .meta { text-align: center; color: #64748b; font-size: 9px; margin-bottom: 4px; }
    .meta.filter { font-weight: bold; color: #1a3c5e; margin-bottom: 12px; }
    /* Fixed widths: left to itself, DomPDF re-balances the columns around one long name and every row wraps. */
    table.data { width: 100%; border-collapse: separate; border-spacing: 0; table-layout: fixed; }
    table.data th:nth-child(1) { width: 4%; }
    table.data th:nth-child(2) { width: 18%; }
    table.data th:nth-child(3) { width: 9%; }
    table.data th:nth-child(4) { width: 10%; }
    table.data th:nth-child(5) { width: 17%; }
    table.data th:nth-child(6) { width: 9.5%; }
    table.data th:nth-child(7) { width: 9.5%; }
    table.data th:nth-child(8) { width: 15%; }
    table.data th:nth-child(9) { width: 8%; }
    table.data th { background: #1a3c5e; color: #fff; text-align: left; padding: 6px 5px; font-size: 10px; text-transform: uppercase; }
    table.data td { padding: 4px 5px; border-bottom: 1px solid #e2e8f0; }
    table.data tr { page-break-inside: avoid; }
    .empty { text-align: center; color: #94a3b8; padding: 24px; }
    .total { margin-top: 8px; text-align: right; font-weight: bold; color: #1a3c5e; font-size: 10px; }
    .footer { position: fixed; bottom: -26px; left: 0; right: 0; text-align: center; color: #94a3b8; font-size: 8px; }
</style>
</head>
<body>
    <div class="footer">{{ $churchName }} — Attendance Records — Page <script type="text/php">if(isset($pdf)){$pdf->page_text(745,566,"{PAGE_NUM}/{PAGE_COUNT}",null,8,array(0.6,0.6,0.6));}</script></div>

    <div class="letterhead">
        <h1>{{ $churchName }}</h1>
        <div class="report-title">Attendance Records</div>
    </div>
    <div class="meta">Generated {{ $generatedAt }}</div>
    <div class="meta filter">{{ $description }}</div>

    {{-- One small table per page: DomPDF's memory grows steeply with the length of a single table. --}}
    @php($pages = \App\Services\Attendance\AttendanceLogPdfPages::split($rows))
    @foreach($pages as $page)
    @continue(! $loop->first && $page === [])
    <table class="data" @unless($loop->first) style="page-break-before: always;" @endunless>
        <thead>
            <tr>
                @foreach($columns as $column)
                <th>{{ $column }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse($page as $n => $row)
            <tr>
                <td>{{ $n + 1 }}</td>
                @if($row['check_in'] === '' && $row['method'] === '')
                {{-- Nothing to show under Check-in time or Method, so a long status may use their width. --}}
                @foreach(array_slice($row, 0, 5) as $value)
                <td>{{ $value }}</td>
                @endforeach
                <td colspan="3">{{ $row['status'] }}</td>
                @else
                @foreach($row as $value)
                <td>{{ $value }}</td>
                @endforeach
                @endif
            </tr>
            @empty
            <tr><td colspan="{{ count($columns) }}" class="empty">No attendance records.</td></tr>
            @endforelse
        </tbody>
    </table>
    @endforeach

    <div class="total">{{ number_format(count($rows)) }} {{ count($rows) === 1 ? 'record' : 'records' }}</div>
</body>
</html>
