@extends('layouts.app')

@section('title', 'Receipt ' . $receipt->number)

@section('content')

<div style="margin-bottom:20px; display:flex; justify-content:space-between; align-items:flex-end; gap:12px; flex-wrap:wrap;">
    <div>
        <a href="{{ route('finance.index') }}" style="color:#64748b; font-size:13px; text-decoration:none;">
            <i class="fas fa-arrow-left"></i> Back to Finance
        </a>
        <h2 style="font-size:20px; font-weight:700; color:#1e293b; margin-top:4px;">Receipt {{ $receipt->number }}</h2>
    </div>
    <div class="toolbar" id="receipt-actions">
        @if($lines->isNotEmpty())
            <a href="{{ route('finance.receipts.print', $receipt) }}" class="btn-primary btn-sm" target="_blank"><i class="fas fa-print"></i> Print receipt</a>
        @endif
        @if($lines->isNotEmpty())
            @can('delete finance')
                <form method="POST" action="{{ route('finance.receipts.destroy', $receipt) }}" onsubmit="return confirm('Void receipt {{ $receipt->number }}? All {{ $lines->count() }} payments on it will be removed from the books.')">
                    @csrf @method('DELETE')
                    <button type="submit" class="btn-danger btn-sm"><i class="fas fa-trash"></i> Void whole receipt</button>
                </form>
            @endcan
        @endif
        @can('create finance')
            <a href="{{ route('finance.receipts.create') }}" class="btn-outline btn-sm"><i class="fas fa-plus"></i> Record another receipt</a>
        @endcan
    </div>
</div>

<div class="card" style="margin-bottom:20px;">
    <div class="card-header">
        <div class="card-title"><i class="fas fa-receipt" style="color:#16a34a; margin-right:8px;"></i>Payments on this receipt</div>
    </div>
    <div class="card-body">
        @if($lines->isEmpty())
            <p style="color:#b91c1c; font-size:14px;">Every payment on this receipt has been voided.</p>
        @else
            <div class="grid-3" style="margin-bottom:16px; font-size:13px;">
                <div><div style="color:#94a3b8; font-size:12px;">Received from</div><strong>{{ $first->payer_label }}</strong></div>
                <div><div style="color:#94a3b8; font-size:12px;">Date</div><strong>{{ $first->transaction_date->format('d M Y') }}</strong></div>
                <div><div style="color:#94a3b8; font-size:12px;">Method</div><strong>{{ $first->payment_method }}</strong></div>
                <div><div style="color:#94a3b8; font-size:12px;">Paid into</div><strong>{{ $cashAccount ? $cashAccount->code . ' — ' . $cashAccount->name : '—' }}</strong></div>
                @if($first->churchService)
                    <div><div style="color:#94a3b8; font-size:12px;">Service</div><strong>{{ $first->churchService->name }}</strong></div>
                @endif
                <div><div style="color:#94a3b8; font-size:12px;">Recorded by</div><strong>{{ $first->recordedBy?->name ?? 'System' }}</strong></div>
            </div>

            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Reference</th>
                            <th>Type</th>
                            <th>Account</th>
                            <th>Pledge</th>
                            <th style="text-align:right;">Amount</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($lines as $line)
                            @php($pledge = $payments->get($line->id)?->pledge)
                            <tr>
                                <td style="font-family:monospace;"><a href="{{ route('finance.show', $line) }}">{{ $line->reference }}</a></td>
                                <td>{{ $line->type }}@if($line->description)<div style="color:#94a3b8; font-size:12px;">{{ $line->description }}</div>@endif</td>
                                <td>{{ $line->account ? $line->account->code . ' — ' . $line->account->name : '—' }}</td>
                                <td>
                                    @if($pledge)
                                        {{ $pledge->harvest?->name }}
                                        <div style="color:#94a3b8; font-size:12px;">{{ $pledge->isGiver() ? 'Harvest giver' : $pledge->reference . ', balance GH₵ ' . number_format($pledge->balance, 2) }}</div>
                                    @else
                                        —
                                    @endif
                                </td>
                                <td style="text-align:right; white-space:nowrap;">
                                    GH₵ {{ number_format($line->amount, 2) }}
                                    @if($line->status !== 'Confirmed')<div style="color:#b45309; font-size:12px;">{{ $line->status }}, not in the total</div>@endif
                                </td>
                                <td style="text-align:right;">
                                    @can('edit finance')
                                        <a href="{{ route('finance.edit', $line) }}" class="btn-outline btn-sm">Edit</a>
                                    @endcan
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr>
                            <td colspan="4" style="text-align:right; font-weight:700;">Total</td>
                            <td style="text-align:right; font-weight:700; white-space:nowrap;">GH₵ {{ number_format($total, 2) }}</td>
                            <td></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        @endif

        @if($voided->isNotEmpty())
            <p style="margin-top:14px; font-size:13px; color:#94a3b8;">
                Voided, not in the total:
                @foreach($voided as $line)
                    <s>{{ $line->reference }} {{ $line->type }} GH₵ {{ number_format($line->amount, 2) }}</s>@if(! $loop->last), @endif
                @endforeach
            </p>
        @endif
    </div>
</div>

@endsection
