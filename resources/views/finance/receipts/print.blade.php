<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Receipt — {{ $receipt->number }}</title>
<style>
    * { margin:0; padding:0; box-sizing:border-box; }
    body { font-family:'Segoe UI', Arial, sans-serif; background:#fff; color:#1e293b; font-size:12px; }
    html, body { width:300px; margin:0 auto; }

    .print-btn { text-align:center; margin:20px 0; }
    .print-btn button { background:#1a3c5e; color:#fff; border:none; padding:10px 24px; border-radius:6px; font-size:14px; cursor:pointer; }

    .receipt { width:280px; margin:0 auto; padding:12px 14px; background:#fff; box-shadow:0 2px 10px rgba(0,0,0,0.1); }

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

    .void { text-align:center; margin:16px 0; }
    .void span { display:inline-block; border:2px solid #dc2626; color:#dc2626; font-size:11px; font-weight:900; padding:4px 16px; letter-spacing:3px; text-transform:uppercase; }

    .footer { text-align:center; margin-top:10px; }
    .footer-msg { font-size:10px; color:#64748b; line-height:1.8; }
    .footer-brand { font-size:9px; color:#94a3b8; margin-top:6px; letter-spacing:1px; text-transform:uppercase; }
    .thank-you { font-size:13px; font-weight:700; color:#1a3c5e; text-transform:uppercase; letter-spacing:2px; margin:6px 0; }

    @page { size: 80mm auto; margin: 0; }
    @media print {
        body { background:#fff; margin:0; }
        .receipt { width:80mm; box-shadow:none; margin:0; padding:6px 8px; }
        .print-btn { display:none; }
        .line { break-inside:avoid; }
    }
</style>
</head>
<body>

<div class="print-btn"><button onclick="window.print()">Print this receipt</button></div>

<div class="receipt">
    <div class="logo-section">
        <img src="{{ asset('images/aog-logo.png') }}" alt="{{ config('app.name') }}" class="logo-img">
        <div class="church-name">{{ config('app.name') }}</div>
        <div class="church-sub">{{ config('app.location', '') }}</div>
    </div>

    <hr class="solid">
    <div class="receipt-title">*** Official Receipt ***</div>

    <div class="ref-section">
        <div class="ref-label">Receipt Number</div>
        <div class="ref-number">{{ $receipt->number }}</div>
    </div>

    @if($lines->isEmpty())
        <div class="void"><span>Voided</span></div>
    @else
        <hr class="dashed">

        <div class="detail-row"><div class="detail-label">Date</div><div class="detail-value">{{ $first->transaction_date->format('d M Y') }}</div></div>
        <hr class="dotted">
        <div class="detail-row"><div class="detail-label">Received From</div><div class="detail-value">{{ $first->payer_label }}</div></div>
        <hr class="dotted">
        @if($first->member)
        <div class="detail-row"><div class="detail-label">Member ID</div><div class="detail-value">{{ $first->member->member_id }}</div></div>
        <hr class="dotted">
        @endif
        <div class="detail-row"><div class="detail-label">Method</div><div class="detail-value">{{ $first->payment_method }}</div></div>
        <hr class="dotted">
        @if($first->mobile_money_number)
        <div class="detail-row"><div class="detail-label">MoMo No.</div><div class="detail-value">{{ $first->mobile_money_number }}</div></div>
        <hr class="dotted">
        @endif
        @if($first->cheque_number)
        <div class="detail-row"><div class="detail-label">Cheque No.</div><div class="detail-value">{{ $first->cheque_number }}</div></div>
        <hr class="dotted">
        @endif
        @if($first->bank_name)
        <div class="detail-row"><div class="detail-label">Bank</div><div class="detail-value">{{ $first->bank_name }}</div></div>
        <hr class="dotted">
        @endif
        @if($first->churchService)
        <div class="detail-row"><div class="detail-label">Service</div><div class="detail-value">{{ $first->churchService->name }}</div></div>
        <hr class="dotted">
        @endif
        <div class="detail-row"><div class="detail-label">Recorded By</div><div class="detail-value">{{ $first->recordedBy?->name ?? 'System' }}</div></div>

        <hr class="solid">

        @foreach($lines as $line)
            @php($pledge = $payments->get($line->id)?->pledge)
            <div class="line">
                <div class="line-head">
                    <div class="line-type">{{ $line->type }}</div>
                    <div class="line-amount">GHS {{ number_format($line->amount, 2) }}</div>
                </div>
                <div class="line-sub">
                    {{ $line->reference }}@if($line->status !== 'Confirmed') ({{ $line->status }}, not in the total)@endif
                    @if($pledge)
                        <br>{{ $pledge->harvest?->name }}
                        @if($pledge->isGiver())
                            (harvest gift)
                        @else
                            <br>Pledge {{ $pledge->reference }}: paid {{ number_format($pledge->total_paid, 2) }} of {{ number_format($pledge->amount_pledged, 2) }}
                            <br>Balance remaining: GHS {{ number_format(max(0, $pledge->balance), 2) }}
                        @endif
                    @endif
                    @if($line->description)
                        <br>{{ \Illuminate\Support\Str::limit($line->description, 60) }}
                    @endif
                </div>
            </div>
        @endforeach

        <div class="amount-section">
            <div class="amount-label">Total Received</div>
            <div class="amount-value">GHS {{ number_format($total, 2) }}</div>
        </div>
    @endif

    <hr class="dashed">

    <div class="footer">
        <div class="thank-you">Thank You!</div>
        <div class="footer-msg">
            God bless you for your giving.<br>
            Please keep this receipt for your records.<br>
            {{ now()->format('d M Y, g:i A') }}
        </div>
        <div class="footer-brand">— {{ config('app.name') }} IMS —</div>
    </div>
</div>

</body>
</html>
