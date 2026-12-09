<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<style>
    body { font-family: 'DejaVu Sans', sans-serif; font-size: 12px; color: #1e293b; }
    .slip { page-break-after: always; }
    .slip:last-child { page-break-after: auto; }
    .church { text-align: center; font-weight: bold; font-size: 14px; line-height: 1.5; }
    .title { text-align: center; font-size: 16px; font-weight: bold; margin: 14px 0 2px; letter-spacing: 2px; }
    .month { text-align: center; font-size: 13px; margin-bottom: 18px; color: #475569; }
    table { width: 100%; border-collapse: collapse; }
    .who td { padding: 4px 0; }
    .who td.k { width: 28%; color: #64748b; }
    .pay { margin-top: 18px; }
    .pay th, .pay td { border: 1px solid #cbd5e1; padding: 8px 10px; }
    .pay th { background: #f1f5f9; text-align: left; }
    .pay td.n, .pay th.n { text-align: right; }
    .net td { font-weight: bold; font-size: 14px; background: #f8fafc; }
    .foot { margin-top: 26px; font-size: 10px; color: #64748b; text-align: center; }
</style>
</head>
<body>
@foreach($lines as $line)
    @php $account = (string) $line->bank_account_no; @endphp
    <div class="slip">
        <div class="church">
            @foreach($headings as $heading){{ $heading }}<br>@endforeach
        </div>
        <div class="title">PAYSLIP</div>
        <div class="month">{{ $run->monthLabel() }}</div>

        <table class="who">
            <tr><td class="k">Name</td><td><strong>{{ $line->full_name }}</strong></td></tr>
            <tr><td class="k">Job title</td><td>{{ $line->job_title }}</td></tr>
            <tr><td class="k">Category</td><td>{{ $line->category }}</td></tr>
            <tr><td class="k">SSNIT number</td><td>{{ $line->ssnit_no ?: '—' }}</td></tr>
            <tr><td class="k">TIN</td><td>{{ $line->tin ?: '—' }}</td></tr>
            <tr><td class="k">Paid to</td><td>{{ $line->bank_name }}, account ending {{ mb_substr($account, -4) }}</td></tr>
        </table>

        <table class="pay">
            <tr><th>Description</th><th class="n">Amount (GH₵)</th></tr>
            <tr><td>Basic salary</td><td class="n">{{ number_format((float) $line->basic, 2) }}</td></tr>
            <tr><td>Less: SSNIT employee contribution</td><td class="n">{{ number_format((float) $line->ssnit_employee, 2) }}</td></tr>
            <tr><td>Less: PAYE (income tax)</td><td class="n">{{ number_format((float) $line->paye, 2) }}</td></tr>
            <tr class="net"><td>NET PAY</td><td class="n">{{ number_format((float) $line->net, 2) }}</td></tr>
        </table>

        <div class="foot">Paid by bank transfer. This is a confidential document.</div>
    </div>
@endforeach
</body>
</html>
