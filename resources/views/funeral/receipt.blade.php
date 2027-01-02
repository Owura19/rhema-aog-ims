@php
    $cedi = fn ($v) => 'GH₵ '.number_format((float) $v, 2);
    $mon = fn (string $p) => \Carbon\Carbon::createFromFormat('!Y-m', $p)->format('M Y');
    $standing = $snap['standing'] ?? [];
    $methodName = ucfirst(strtolower(str_replace('_', ' ', $receipt->payment_method)));
    $page = $size === 'a4' ? 'A4' : 'A5';
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Receipt {{ $receipt->number }}</title>
    <style>
        @page { size: {{ $page }} portrait; margin: 12mm; }
        * { box-sizing: border-box; }
        body { font-family: Arial, Helvetica, sans-serif; color: #111827; margin: 0; background: #f1f5f9; }
        .sheet { position: relative; max-width: {{ $size === 'a4' ? '210mm' : '148mm' }}; margin: 16px auto; padding: 14mm; background: #fff; border: 1px solid #cbd5e1; }
        h1 { font-size: 18px; margin: 0; } .sub { font-size: 12px; color: #475569; margin-top: 2px; }
        .no { font-size: 20px; font-weight: 700; margin: 12px 0 2px; }
        dl { display: grid; grid-template-columns: 34% 66%; gap: 4px 8px; font-size: 13px; margin: 12px 0; } dt { color: #475569; } dd { margin: 0; font-weight: 600; }
        table { width: 100%; border-collapse: collapse; font-size: 13px; margin: 10px 0; }
        th, td { border-bottom: 1px solid #e2e8f0; padding: 5px 4px; text-align: left; } td.r, th.r { text-align: right; }
        tfoot td { font-weight: 700; border-bottom: 0; border-top: 2px solid #111827; }
        .standing { font-size: 13px; margin-top: 12px; padding-top: 8px; border-top: 1px dashed #94a3b8; } .standing div { margin: 3px 0; }
        .void-stamp { position: absolute; top: 40%; left: 50%; transform: translate(-50%, -50%) rotate(-20deg); font-size: 64px; font-weight: 800; color: rgba(185, 28, 28, .35); border: 6px solid rgba(185, 28, 28, .35); padding: 0 18px; letter-spacing: 6px; }
        .void-note { color: #991b1b; font-weight: 700; font-size: 13px; margin-top: 8px; }
        .bar { max-width: 210mm; margin: 12px auto 0; display: flex; gap: 10px; flex-wrap: wrap; font-size: 13px; align-items: center; padding: 0 8px; }
        .bar a, .bar button { color: #1e3a8a; background: #fff; border: 1px solid #94a3b8; border-radius: 6px; padding: 6px 12px; text-decoration: none; font-size: 13px; cursor: pointer; }
        .flash { background: #dcfce7; color: #166534; padding: 8px 12px; border-radius: 6px; max-width: 210mm; margin: 12px auto 0; font-size: 13px; }
        .note { max-width: 210mm; margin: 8px auto; font-size: 13px; color: #475569; padding: 0 8px; }
        @media print {
            body { background: #fff; } .sheet { border: 0; margin: 0; padding: 0; max-width: none; }
            .no-print { display: none !important; }
        }
    </style>
</head>
<body>
@if(session('success'))<div class="flash no-print">{{ session('success') }}</div>@endif
<div class="bar no-print">
    <button type="button" onclick="window.print()">Print</button>
    @if($size === 'a4')
        <a href="{{ route('funeral.receipts.show', ['receiptId' => $receipt->id]) }}">Print on A5 instead</a>
    @else
        <a href="{{ route('funeral.receipts.show', ['receiptId' => $receipt->id, 'size' => 'a4']) }}">Print on A4</a>
    @endif
    @if($canRecord)<a href="{{ route('funeral.record') }}">Record another payment</a>@endif
    @if($canViewMember)<a href="{{ route('funeral.show', $receipt->payer_membership_id) }}">Open the membership</a>@endif
</div>

<div class="sheet">
    @if($void)<div class="void-stamp">VOID</div>@endif
    <h1>Rhema AoG · Funeral Board</h1>
    <div class="sub">Funeral dues receipt</div>
    <div class="no">{{ $receipt->number }}</div>

    <dl>
        <dt>Date paid</dt><dd>{{ $receipt->payment_date->format('j M Y') }}</dd>
        <dt>Recorded on</dt><dd>{{ $receivedOn->format('j M Y, H:i') }}</dd>
        <dt>Received from</dt><dd>{{ $snap['payer_name'] ?? '—' }}</dd>
        <dt>Funeral no.</dt><dd>{{ $snap['funeral_no'] ?? '—' }}</dd>
    </dl>

    <table>
        <thead><tr><th>Month</th><th class="r">Paid now</th><th></th></tr></thead>
        <tbody>
        @foreach($snap['lines'] ?? [] as $line)
            <tr>
                <td>{{ $mon($line['period']) }}</td>
                <td class="r">{{ $cedi($line['pay']) }}</td>
                <td>@if($line['part'])part: {{ $cedi($line['after']) }} of {{ $cedi($line['rate']) }}@else paid in full @endif</td>
            </tr>
        @endforeach
        </tbody>
        <tfoot><tr><td>Total</td><td class="r">{{ $cedi($receipt->total) }}</td><td></td></tr></tfoot>
    </table>

    <dl>
        <dt>Paid by</dt><dd>{{ $methodName }}</dd>
        <dt>Received by</dt><dd>{{ $snap['received_by'] ?? '—' }}</dd>
    </dl>

    @if($standing)
    <div class="standing">
        <div><strong>Standing after payment</strong> · @include('funeral._standing_badge', ['verdict' => $standing['verdict']])</div>
        @if(($standing['dues_months'] ?? 0) > 0)<div>Dues still owed: {{ $cedi($standing['dues_owed']) }} ({{ $standing['dues_months'] }} {{ $standing['dues_months'] === 1 ? 'month' : 'months' }})</div>@endif
        @if(($standing['levies_unpaid'] ?? 0) > 0)<div>Levies still owed: {{ $cedi($standing['levies_owed']) }} ({{ $standing['levies_unpaid'] }})</div>@endif
        @if(!empty($standing['paid_through']))<div>Dues paid through {{ $mon($standing['paid_through']) }}</div>@endif
        <div style="font-size:11px; color:#64748b;">{{ $standing['per_records_to'] ?? '' }}</div>
    </div>
    @endif

    @if($void)
        <div class="void-note">VOID{{ $receipt->void_reason ? ': '.$receipt->void_reason : '' }}</div>
    @endif
</div>

@if($receipt->notes)
    <div class="note no-print"><strong>Notes (not printed):</strong> {{ $receipt->notes }}</div>
@endif
</body>
</html>
