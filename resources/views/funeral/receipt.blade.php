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
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Receipt — {{ $receipt->number }}</title>
<style>
    /* Styled like the church's giving receipt (finance/receipts/print). Same look; the paper is A5 or A4 instead of a till roll. */
    * { margin:0; padding:0; box-sizing:border-box; }
    body { font-family:'Segoe UI', Arial, sans-serif; background:#fff; color:#1e293b; font-size:12px; }
    html, body { width:100%; margin:0 auto; }

    .print-btn { text-align:center; margin:20px 0 10px; display:flex; gap:8px; justify-content:center; flex-wrap:wrap; }
    .print-btn button, .print-btn a { background:#1a3c5e; color:#fff; border:none; padding:10px 20px; border-radius:6px; font-size:14px; cursor:pointer; text-decoration:none; font-family:inherit; }
    .print-btn a.alt { background:#fff; color:#1a3c5e; border:1px solid #1a3c5e; padding:9px 19px; }
    .flash { width:280px; margin:10px auto 0; background:#dcfce7; color:#166534; padding:8px 12px; border-radius:6px; font-size:12px; text-align:center; }
    .screen-note { width:280px; margin:10px auto; font-size:11px; color:#64748b; text-align:center; }

    .receipt { position:relative; width:280px; margin:0 auto; padding:12px 14px; background:#fff; box-shadow:0 2px 10px rgba(0,0,0,0.1); }

    .logo-section { text-align:center; margin-bottom:12px; }
    .logo-img { width:52px; height:auto; margin:0 auto 6px; display:block; }
    .church-name { font-size:13px; font-weight:700; color:#1a3c5e; text-transform:uppercase; letter-spacing:1px; }
    .church-sub { font-size:10px; color:#94a3b8; margin-top:2px; }

    .dashed { border:none; border-top:1px dashed #cbd5e1; margin:6px 0; }
    .solid  { border:none; border-top:2px solid #1a3c5e; margin:6px 0; }
    .dotted { border:none; border-top:1px dotted #cbd5e1; margin:4px 0; }

    .receipt-title { text-align:center; font-size:11px; font-weight:700; letter-spacing:3px; text-transform:uppercase; color:#64748b; margin:6px 0; }

    .ref-section { text-align:center; margin:10px 0; }
    .ref-number { font-size:14px; font-weight:900; color:#1a3c5e; letter-spacing:2px; font-family:'Consolas','Courier New',monospace; }
    .ref-label { font-size:9px; color:#94a3b8; text-transform:uppercase; letter-spacing:1px; }

    .amount-section { text-align:center; background:#1a3c5e; color:#fff; padding:10px 8px; border-radius:6px; margin:8px 0; }
    .amount-label { font-size:9px; letter-spacing:2px; text-transform:uppercase; color:rgba(255,255,255,0.6); margin-bottom:4px; }
    .amount-value { font-size:22px; font-weight:900; color:#e8a020; letter-spacing:1px; }

    .detail-row { display:table; width:100%; padding:3px 0; }
    .detail-label { display:table-cell; font-size:10px; color:#94a3b8; text-transform:uppercase; letter-spacing:0.5px; width:45%; font-weight:700; }
    .detail-value { display:table-cell; font-size:11px; font-weight:700; color:#1e293b; text-align:right; }

    .line { padding:5px 0; border-bottom:1px dotted #cbd5e1; }
    .line-head { display:table; width:100%; }
    .line-type { display:table-cell; font-size:11px; font-weight:700; }
    .line-amount { display:table-cell; font-size:11px; font-weight:700; text-align:right; white-space:nowrap; }
    .line-sub { font-size:9px; color:#64748b; margin-top:2px; line-height:1.5; }

    .standing { margin:8px 0 2px; }
    .standing .detail-value { font-weight:600; }
    .standing-note { font-size:9px; color:#94a3b8; text-align:center; margin-top:4px; }

    .void { text-align:center; margin:12px 0; }
    .void span { display:inline-block; border:2px solid #dc2626; color:#dc2626; font-size:11px; font-weight:900; padding:4px 16px; letter-spacing:3px; text-transform:uppercase; }
    .void-reason { font-size:10px; color:#dc2626; margin-top:4px; }
    .void-stamp { position:absolute; top:38%; left:50%; transform:translate(-50%,-50%) rotate(-25deg); font-size:54px; font-weight:900; color:rgba(220,38,38,0.28); border:5px solid rgba(220,38,38,0.28); padding:0 14px; letter-spacing:5px; pointer-events:none; }

    .footer { text-align:center; margin-top:10px; }
    .footer-msg { font-size:10px; color:#64748b; line-height:1.8; }
    .footer-brand { font-size:9px; color:#94a3b8; margin-top:6px; letter-spacing:1px; text-transform:uppercase; }
    .thank-you { font-size:13px; font-weight:700; color:#1a3c5e; text-transform:uppercase; letter-spacing:2px; margin:6px 0; }

    @page { size: {{ $page }} portrait; margin: 12mm; }
    @media print {
        body { background:#fff; margin:0; }
        .receipt { width:{{ $size === 'a4' ? '120mm' : '100mm' }}; box-shadow:none; margin:0 auto; padding:6px 8px; }
        .no-print { display: none !important; }
        .line { break-inside:avoid; }
    }
</style>
</head>
<body>

@if(session('success'))<div class="flash no-print">{{ session('success') }}</div>@endif
<div class="print-btn no-print">
    <button type="button" onclick="window.print()">Print this receipt</button>
    @if($size === 'a4')
        <a class="alt" href="{{ route('funeral.receipts.show', ['receiptId' => $receipt->id]) }}">Print on A5 instead</a>
    @else
        <a class="alt" href="{{ route('funeral.receipts.show', ['receiptId' => $receipt->id, 'size' => 'a4']) }}">Print on A4</a>
    @endif
    @if($canRecord)<a class="alt" href="{{ route('funeral.record') }}">Record another payment</a>@endif
    @if($canViewMember)<a class="alt" href="{{ route('funeral.show', $receipt->payer_membership_id) }}">Open the membership</a>@endif
</div>

<div class="receipt">
    @if($void)<div class="void-stamp">VOID</div>@endif

    <div class="logo-section">
        <img src="{{ asset('images/aog-logo.png') }}" alt="{{ config('app.name') }}" class="logo-img">
        <div class="church-name">Rhema AoG · Funeral Board</div>
        <div class="church-sub">{{ config('app.location', '') }}</div>
    </div>

    <hr class="solid">
    <div class="receipt-title">Funeral dues receipt</div>

    <div class="ref-section">
        <div class="ref-label">Receipt Number</div>
        <div class="ref-number">{{ $receipt->number }}</div>
    </div>

    <hr class="dashed">

    <div class="detail-row"><div class="detail-label">Date paid</div><div class="detail-value">{{ $receipt->payment_date->format('j M Y') }}</div></div>
    <hr class="dotted">
    <div class="detail-row"><div class="detail-label">Recorded on</div><div class="detail-value">{{ $receivedOn->format('j M Y, H:i') }}</div></div>
    <hr class="dotted">
    <div class="detail-row"><div class="detail-label">Received from</div><div class="detail-value">{{ $snap['payer_name'] ?? '—' }}</div></div>
    <hr class="dotted">
    <div class="detail-row"><div class="detail-label">Funeral no.</div><div class="detail-value">{{ $snap['funeral_no'] ?? '—' }}</div></div>
    <hr class="dotted">
    <div class="detail-row"><div class="detail-label">Paid by</div><div class="detail-value">{{ $methodName }}</div></div>
    <hr class="dotted">
    <div class="detail-row"><div class="detail-label">Received by</div><div class="detail-value">{{ $snap['received_by'] ?? '—' }}</div></div>

    <hr class="solid">

    @foreach($snap['lines'] ?? [] as $line)
        <div class="line">
            <div class="line-head">
                <div class="line-type">{{ $mon($line['period']) }}</div>
                <div class="line-amount">{{ $cedi($line['pay']) }}</div>
            </div>
            <div class="line-sub">@if($line['part'])part: {{ $cedi($line['after']) }} of {{ $cedi($line['rate']) }}@else paid in full @endif</div>
        </div>
    @endforeach

    <div class="amount-section">
        <div class="amount-label">Total Received</div>
        <div class="amount-value">{{ $cedi($receipt->total) }}</div>
    </div>

    @if($standing)
    <hr class="dashed">
    <div class="standing">
        <div class="detail-row"><div class="detail-label">Standing after payment</div><div class="detail-value">@include('funeral._standing_badge', ['verdict' => $standing['verdict']])</div></div>
        @if(($standing['dues_months'] ?? 0) > 0)
            <div class="detail-row"><div class="detail-label">Dues still owed</div><div class="detail-value">{{ $cedi($standing['dues_owed']) }} ({{ $standing['dues_months'] }} {{ $standing['dues_months'] === 1 ? 'month' : 'months' }})</div></div>
        @endif
        @if(($standing['levies_unpaid'] ?? 0) > 0)
            <div class="detail-row"><div class="detail-label">Levies still owed</div><div class="detail-value">{{ $cedi($standing['levies_owed']) }} ({{ $standing['levies_unpaid'] }})</div></div>
        @endif
        @if(!empty($standing['paid_through']))
            <div class="detail-row"><div class="detail-label">Dues paid through</div><div class="detail-value">{{ $mon($standing['paid_through']) }}</div></div>
        @endif
        <div class="standing-note">{{ $standing['per_records_to'] ?? '' }}</div>
    </div>
    @endif

    @if($void)
        <hr class="solid">
        <div class="void"><span>VOID</span>@if($receipt->void_reason)<div class="void-reason">{{ $receipt->void_reason }}</div>@endif</div>
    @endif

    <hr class="dashed">

    <div class="footer">
        <div class="thank-you">Thank You!</div>
        <div class="footer-msg">
            God bless you for your giving.<br>
            Please keep this receipt for your records.
        </div>
        <div class="footer-brand">— {{ config('app.name') }} IMS —</div>
    </div>
</div>

@if($receipt->notes)
    <div class="screen-note no-print"><strong>Notes (not printed):</strong> {{ $receipt->notes }}</div>
@endif
</body>
</html>
