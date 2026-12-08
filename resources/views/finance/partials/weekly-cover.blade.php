{{-- Page 3, the Cover Note, below its headings. Tables and inline styles so the screen and the PDF share it. --}}
@php($cover = config('weekly_report.cover'))
<div style="text-align:center; margin:8px 0 18px;">
    <img src="data:image/png;base64,{{ base64_encode(file_get_contents(public_path('images/aog-logo.png'))) }}" alt="Assemblies of God" style="width:170px;">
    <div style="font-size:{{ $sectionSize ?? '16px' }}; font-weight:bold; text-decoration:underline; color:#1a3c5e; margin-top:14px;">{{ $cover['section'] }}</div>
</div>

<table style="width:100%; border-collapse:collapse; font-weight:bold;">
    <tr>
        <td></td>
        <td style="text-align:right; padding:0 0 4px;">GHS</td>
    </tr>
    <tr data-cover="total_receipts">
        <td style="padding:10px 8px 10px 0;">{{ $cover['total_receipts'] }}</td>
        <td style="text-align:right; padding:10px 0; white-space:nowrap;">{{ number_format($coverNote['total_receipts'], 2) }}</td>
    </tr>
    <tr data-cover="total_payments" style="color:#b91c1c;">
        <td style="padding:10px 8px 10px 0;">{{ $cover['total_payments'] }}</td>
        <td style="text-align:right; padding:10px 0; white-space:nowrap;">{{ number_format($coverNote['total_payments'], 2) }}</td>
    </tr>
    @if($coverNote['loan_repayments'] !== null)
        <tr data-cover="loan_repayments" style="color:#b91c1c;">
            <td style="padding:10px 8px 10px 0;">{{ $cover['loan_repayments'] }}</td>
            <td style="text-align:right; padding:10px 0; white-space:nowrap;">{{ number_format($coverNote['loan_repayments'], 2) }}</td>
        </tr>
    @endif
    <tr data-cover="balance">
        <td style="padding:10px 8px 10px 0;">{{ $cover['balance'] }}</td>
        <td style="text-align:right; padding:10px 0; white-space:nowrap; border-top:1px solid #1e293b; border-bottom:3px double #1e293b;">{{ number_format($coverNote['balance'], 2) }}</td>
    </tr>
    @if($coverNote['loan_balance'] !== null)
        {{-- the gap keeps this amount's line apart from the double line above it --}}
        <tr><td colspan="2" style="height:6px;"></td></tr>
        <tr data-cover="loan_balance">
            <td style="padding:10px 8px 10px 0;">{{ $cover['loan_balance'] }}</td>
            <td style="text-align:right; padding:10px 0; white-space:nowrap; border-top:1px solid #1e293b; border-bottom:3px double #1e293b;">{{ number_format($coverNote['loan_balance'], 2) }}</td>
        </tr>
    @endif
</table>

<table data-signatures style="width:100%; border-collapse:collapse; margin-top:48px; text-align:center; font-weight:bold; table-layout:fixed;">
    <tr>
        @foreach($cover['signatures'] as $who)
            <td style="padding:0 6px; text-align:center;">{{ $who }}</td>
        @endforeach
    </tr>
    <tr>
        @foreach($cover['signatures'] as $who)
            <td style="padding:0 12px;"><div style="border-bottom:1px dotted #1e293b; height:44px;"></div></td>
        @endforeach
    </tr>
    <tr>
        <td></td>
        <td style="padding:30px 6px 0; text-align:center;">{{ $cover['auditor'] }}</td>
        <td></td>
    </tr>
    <tr>
        <td></td>
        <td style="padding:0 12px;"><div style="border-bottom:1px dotted #1e293b; height:44px;"></div></td>
        <td></td>
    </tr>
</table>
