{{-- The analysis page. Tables and inline styles so the screen and the PDF share it; $size sets the type, $headingSize the headings above it. --}}
@php
    $money = fn (float $amount) => number_format($amount, 2);
    // Larger section headings only where asked for (the PDF).
    $head = 'padding:5px 0 1px; font-weight:bold; text-decoration:underline;' . (isset($sectionSize) ? " font-size:{$sectionSize};" : '');
    $cell = 'padding:1px 0;';
    $number = 'padding:1px 0 1px 8px; text-align:right; white-space:nowrap;';
    $total = 'font-weight:bold; border-top:1px solid #1e293b;';
    // One table per section, so a PDF page breaks between sections rather than inside one.
    $table = "width:100%; border-collapse:collapse; page-break-inside:avoid; font-size:{$size};";
    $columns = '<tr><td style="width:60%; padding:0;"></td><td style="width:20%; padding:0;"></td><td style="width:20%; padding:0;"></td></tr>';
@endphp

<div style="text-align:center; font-weight:bold; color:#1a3c5e; border-bottom:2px solid #1a3c5e; padding-bottom:6px; margin-bottom:4px;{{ isset($headingSize) ? " font-size:{$headingSize};" : '' }}">
    <div>{{ $analysis['heading'] }}</div>
    <div>{{ config('weekly_report.analysis.church') }}</div>
    <div>{{ config('weekly_report.analysis.address') }}</div>
    <div>{{ $title }}</div>
</div>

<table style="{{ $table }}">
    {!! $columns !!}
    <tr><td></td><td></td><td style="{{ $number }} font-weight:bold;">GH&#8373;</td></tr>
</table>

    @foreach($analysis['sections'] as $section)
        <table data-section="{{ $section['key'] }}" style="{{ $table }}">
            {!! $columns !!}
            <tr><td colspan="3" style="{{ $head }}">{{ $section['heading'] }}</td></tr>
            @if($section['tithe'])
                <tr><td style="{{ $cell }}">WEEKLY TITHE</td><td style="{{ $number }}">{{ $money($section['tithe']['total']) }}</td><td></td></tr>
                <tr><td style="{{ $cell }}">LESS 20% TITHE ON TITHE</td><td style="{{ $number }}">{{ $money($section['tithe']['twenty']) }}</td><td></td></tr>
                <tr><td style="{{ $cell }}">80% TITHE REMAINING</td><td></td><td style="{{ $number }}">{{ $money($section['tithe']['eighty']) }}</td></tr>
                <tr><td colspan="3" style="{{ $cell }} font-weight:bold;">OFFERINGS &amp; OTHERS</td></tr>
            @endif
            @foreach($section['lines'] as $line)
                <tr><td style="{{ $cell }}">{{ $line['label'] }}</td><td style="{{ $number }}">{{ $money($line['amount']) }}</td><td></td></tr>
            @endforeach
            @if($section['tithe'])
                <tr><td style="{{ $cell }}">TOTAL OFFERING</td><td></td><td style="{{ $number }}">{{ $money($section['offerings']) }}</td></tr>
            @endif
            <tr data-total="gross"><td style="{{ $cell }} font-weight:bold;">GROSS INCOME</td><td></td><td style="{{ $number }} {{ $total }}">{{ $money($section['gross']) }}</td></tr>
            <tr data-total="expenditure"><td style="{{ $cell }}">LESS EXPENDITURE</td><td></td><td style="{{ $number }}">{{ $money($section['expenditure']) }}</td></tr>
            <tr data-total="net"><td style="{{ $cell }} font-weight:bold;">NET INCOME</td><td></td><td style="{{ $number }} {{ $total }}">{{ $money($section['net']) }}</td></tr>
        </table>
    @endforeach

    @if($analysis['other'])
        <table data-section="other" style="{{ $table }}">
            {!! $columns !!}
            <tr><td colspan="3" style="{{ $head }}">OTHER ACCOUNTS</td></tr>
            @foreach($analysis['other']['lines'] as $line)
                <tr><td style="{{ $cell }}">{{ $line['label'] }}</td><td style="{{ $number }}">{{ $money($line['amount']) }}</td><td></td></tr>
            @endforeach
            <tr data-total="gross"><td style="{{ $cell }} font-weight:bold;">GROSS INCOME</td><td></td><td style="{{ $number }} {{ $total }}">{{ $money($analysis['other']['gross']) }}</td></tr>
            @foreach($analysis['other']['payments'] as $line)
                <tr><td style="{{ $cell }}">Paid: {{ $line['label'] }}</td><td style="{{ $number }}">{{ $money($line['amount']) }}</td><td></td></tr>
            @endforeach
            <tr data-total="expenditure"><td style="{{ $cell }}">LESS EXPENDITURE</td><td></td><td style="{{ $number }}">{{ $money($analysis['other']['expenditure']) }}</td></tr>
            <tr data-total="net"><td style="{{ $cell }} font-weight:bold;">NET INCOME</td><td></td><td style="{{ $number }} {{ $total }}">{{ $money($analysis['other']['net']) }}</td></tr>
        </table>
    @endif

    <table data-section="bottom" style="{{ $table }}">
        {!! $columns !!}
        <tr><td colspan="3" style="padding-top:8px; border-bottom:2px solid #1a3c5e;"></td></tr>
        <tr data-total="gross"><td style="{{ $cell }} font-weight:bold;">GROSS INCOME</td><td></td><td style="{{ $number }} font-weight:bold;">{{ $money($analysis['gross']) }}</td></tr>
        <tr><td colspan="3" style="{{ $cell }} font-weight:bold;">LESS EXPENDITURES</td></tr>
        @forelse($analysis['paid'] as $line)
            <tr><td style="{{ $cell }} padding-left:12px;">{{ $line['label'] }}</td><td style="{{ $number }}">{{ $money($line['amount']) }}</td><td></td></tr>
        @empty
            <tr><td style="{{ $cell }} padding-left:12px;">None</td><td></td><td></td></tr>
        @endforelse
        <tr data-total="expenditure"><td style="{{ $cell }}">TOTAL EXPENDITURES</td><td></td><td style="{{ $number }}">{{ $money($analysis['expenditure']) }}</td></tr>
        <tr data-total="net"><td style="{{ $cell }} font-weight:bold;">NET INCOME</td><td></td><td style="{{ $number }} font-weight:bold; border-top:1px solid #1e293b; border-bottom:3px double #1e293b;">{{ $money($analysis['net']) }}</td></tr>
    </table>

@if($analysis['transfers'])
    <div data-transfers style="font-size:{{ $size }}; margin-top:8px;">
        <div style="font-weight:bold;">TRANSFERS BETWEEN OWN ACCOUNTS (not income or expenditure)</div>
        @foreach($analysis['transfers'] as $transfer)
            <div>{{ \Carbon\Carbon::parse($transfer['date'])->format('d M Y') }}: GHS {{ $money($transfer['amount']) }} from {{ $transfer['from'] }} to {{ $transfer['to'] }}</div>
        @endforeach
    </div>
@endif
