<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<style>
    body { font-family: 'DejaVu Sans', sans-serif; font-size: 11px; color: #1e293b; }
    .church { text-align: center; font-weight: bold; font-size: 14px; line-height: 1.5; }
    .title { text-align: center; font-size: 15px; font-weight: bold; margin: 12px 0 2px; letter-spacing: 1px; }
    .month { text-align: center; font-size: 12px; margin-bottom: 14px; color: #475569; }
    table { width: 100%; border-collapse: collapse; }
    th, td { border: 1px solid #cbd5e1; padding: 7px 8px; }
    th { background: #f1f5f9; text-align: left; }
    td.n, th.n { text-align: right; }
    tr.total td { font-weight: bold; background: #f8fafc; }
    .sign { width: 22%; }
    .foot { margin-top: 18px; font-size: 10px; color: #64748b; }
</style>
</head>
<body>
    <div class="church">@foreach($headings as $heading){{ $heading }}<br>@endforeach</div>
    <div class="title">NON-STAFF ALLOWANCE VOUCHERS</div>
    <div class="month">{{ $run->monthLabel() }}</div>

    <table>
        <tr><th>#</th><th>Name</th><th>Role / description</th><th>Bank</th><th>Account number</th><th class="n">Amount (GH₵)</th><th class="sign">Received (signature)</th></tr>
        @foreach($lines as $i => $line)
            <tr>
                <td>{{ $i + 1 }}</td><td>{{ $line->name }}</td><td>{{ $line->role_description }}</td><td>{{ $line->bank_name }}</td>
                <td>{{ $line->bank_account_no }}</td><td class="n">{{ number_format((float) $line->amount, 2) }}</td><td></td>
            </tr>
        @endforeach
        <tr class="total"><td colspan="5">TOTAL</td><td class="n">{{ number_format((float) $run->total, 2) }}</td><td></td></tr>
    </table>
    <div class="foot">Fixed monthly allowances paid in full. Confidential.</div>
</body>
</html>
