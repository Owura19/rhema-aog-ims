@extends('layouts.app')

@section('title', 'Finance')

@section('content')

<!-- Stats Row -->
<div id="finance-stats" class="stat-grid">
    <div class="stat-card">
        <div class="stat-icon" style="background:#dcfce7;">
            <i class="fas fa-arrow-up" style="color:#16a34a;"></i>
        </div>
        <div>
            <div class="stat-value stat-money">@cedis($stats['total_income'])</div>
            <div class="stat-label">Income {{ $rangeLabel }}</div>
        </div>
    </div>
    <div class="stat-card">
        <div class="stat-icon" style="background:#fee2e2;">
            <i class="fas fa-arrow-down" style="color:#dc2626;"></i>
        </div>
        <div>
            <div class="stat-value stat-money">@cedis($stats['total_expense'])</div>
            <div class="stat-label">Expenses {{ $rangeLabel }}</div>
        </div>
    </div>
    <div class="stat-card">
        <div class="stat-icon" style="background:#dbeafe;">
            <i class="fas fa-hand-holding-heart" style="color:#2563eb;"></i>
        </div>
        <div>
            <div class="stat-value stat-money">@cedis($stats['total_tithes'])</div>
            <div class="stat-label">Tithes {{ $rangeLabel }}</div>
        </div>
    </div>
    <div class="stat-card">
        <div class="stat-icon" style="background:#f3e8ff;">
            <i class="fas fa-church" style="color:#7c3aed;"></i>
        </div>
        <div>
            <div class="stat-value stat-money">@cedis($stats['total_offerings'])</div>
            <div class="stat-label">Offerings {{ $rangeLabel }}</div>
        </div>
    </div>
    <div class="stat-card">
        <div class="stat-icon" style="background:{{ $stats['net_balance'] >= 0 ? '#dcfce7' : '#fee2e2' }};">
            <i class="fas fa-balance-scale" style="color:{{ $stats['net_balance'] >= 0 ? '#16a34a' : '#dc2626' }};"></i>
        </div>
        <div>
            <div class="stat-value stat-money" style="color:{{ $stats['net_balance'] >= 0 ? '#16a34a' : '#dc2626' }};">@cedis($stats['net_balance'])</div>
            <div class="stat-label">Net Balance</div>
        </div>
    </div>
</div>

<!-- Transactions Table -->
<div class="card">
   <div class="card-header" id="finance-header">
    <div class="card-title"><i class="fas fa-money-bill-wave" style="color:#16a34a; margin-right:8px;"></i>Transactions</div>
    <div class="toolbar">
        <a href="{{ route('finance.report') }}" class="btn-outline btn-sm"><i class="fas fa-chart-bar"></i> Reports</a>
        <a href="{{ route('finance.export', ['year' => now()->year]) }}" class="btn-primary btn-sm" style="background:#16a34a;">
            <i class="fas fa-file-excel"></i> Export Excel
        </a>
        <button type="button" class="btn-outline btn-sm" onclick="window.print()"><i class="fas fa-print"></i> Print</button>
        <a href="{{ route("finance.pdf", request()->query()) }}" class="btn-primary btn-sm" style="background:#dc2626;" target="_blank"><i class="fas fa-file-pdf"></i> Export PDF</a>
        @can('create finance')
            <a href="{{ route('finance.receipts.create') }}" class="btn-outline btn-sm"><i class="fas fa-receipt"></i> Record several payments</a>
        @endcan
        <a href="{{ route('finance.create') }}" class="btn-primary toolbar-main"><i class="fas fa-plus"></i> Record Transaction</a>
    </div>
</div>

    <!-- Filters -->
    <div id="finance-filters" style="padding:16px 24px; border-bottom:1px solid #f1f5f9; background:#f8fafc;">
        <form method="GET" action="{{ route('finance.index') }}" class="filter-bar">
            <input type="text" name="search" value="{{ request('search') }}" placeholder="Search ref, receipt, name" class="form-control" style="width:240px;">
            <select name="type" class="form-control" style="width:150px;">
                <option value="">All Types</option>
                @foreach(['Tithe','Offering','First Fruit','Seed','Harvest','Donation','Expense','Other','Revival/Retreat/Seminar','Departments','Unknown MOMO','Fund Raising','All Night'] as $type)
                    <option value="{{ $type }}" {{ request('type') == $type ? 'selected' : '' }}>{{ $type }}</option>
                @endforeach
            </select>
            <select name="category" class="form-control" style="width:130px;">
                <option value="">All Categories</option>
                <option value="Income" {{ request('category') == 'Income' ? 'selected' : '' }}>Income</option>
                <option value="Expense" {{ request('category') == 'Expense' ? 'selected' : '' }}>Expense</option>
            </select>
            <select name="payment_method" class="form-control" style="width:160px;">
                <option value="">All Methods</option>
                @foreach(['Cash','Mobile Money','Bank Transfer','Cheque','Other'] as $method)
                    <option value="{{ $method }}" {{ request('payment_method') == $method ? 'selected' : '' }}>{{ $method }}</option>
                @endforeach
            </select>
            <input type="date" name="date_from" value="{{ request('date_from') }}" class="form-control" style="width:150px;">
            <input type="date" name="date_to" value="{{ request('date_to') }}" class="form-control" style="width:150px;">
            <button type="submit" class="btn-primary"><i class="fas fa-search"></i> Filter</button>
            @if(request()->hasAny(['search','type','category','payment_method','date_from','date_to']))
                <a href="{{ route('finance.index') }}" class="btn-outline"><i class="fas fa-times"></i> Clear</a>
            @endif
        </form>
    </div>

    <!-- Print-only header -->
    <div id="finance-print-header" style="display:none;">
        <h2 style="font-size:18px;font-weight:800;margin-bottom:2px;">{{ config('app.short_name') }}</h2>
        <div style="font-size:13px;margin-bottom:2px;">Transactions</div>
        <div style="font-size:12px;color:#475569;margin-bottom:14px;">
            @if(request()->hasAny(['search','type','category','payment_method','date_from','date_to']))
                Filters:
                @if(request('search')) Search "{{ request('search') }}" @endif
                @if(request('type')) &middot; Type: {{ request('type') }} @endif
                @if(request('category')) &middot; Category: {{ request('category') }} @endif
                @if(request('payment_method')) &middot; Method: {{ request('payment_method') }} @endif
                @if(request('date_from')) &middot; From: {{ request('date_from') }} @endif
                @if(request('date_to')) &middot; To: {{ request('date_to') }} @endif
            @else
                All transactions
            @endif
            &nbsp;&middot;&nbsp; Generated {{ now()->format('M d, Y \a\t g:i A') }}
        </div>
    </div>

    <!-- Table (desktop: scrolls inside the card; phone: one card per transaction) -->
    <div class="table-wrap">
        <table class="table table-cards tx-cards">
            <thead>
                <tr>
                    <th>Reference</th>
                    <th>Payer</th>
                    <th>Type</th>
                    <th>Amount</th>
                    <th>Method</th>
                    <th>Date</th>
                    <th>Status</th>
                    <th class="no-print">Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse($transactions as $transaction)
                <tr>
                    <td class="tx-ref">
                        <span style="font-family:monospace; font-size:13px; background:#f1f5f9; padding:3px 8px; border-radius:4px; white-space:nowrap;">{{ $transaction->reference }}</span>
                    </td>
                    <td class="tx-payer">
                        <div style="font-weight:600; font-size:13px;">{{ $transaction->payer_label }}</div>
                        @if($transaction->churchService)
                            <div style="font-size:11px; color:#94a3b8;">{{ $transaction->churchService->name }}</div>
                        @endif
                        @if(str_starts_with((string) $transaction->receipt_number, 'RCT-'))
                            <a href="{{ route('finance.index', ['search' => $transaction->receipt_number]) }}" style="font-size:11px; font-family:monospace;" title="Show every payment on this receipt">{{ $transaction->receipt_number }}</a>
                        @endif
                    </td>
                    <td class="tx-type">
                        <span class="badge {{ $transaction->category === 'Income' ? 'badge-success' : 'badge-danger' }}">
                            {{ $transaction->type }}
                        </span>
                    </td>
                    <td class="tx-amount">
                        <span class="money" style="font-weight:700; font-size:15px; color:{{ $transaction->category === 'Income' ? '#16a34a' : '#dc2626' }};">
                            {{ $transaction->category === 'Expense' ? '-' : '+' }} @cedis($transaction->amount)
                        </span>
                    </td>
                    <td class="tx-method" style="font-size:13px; color:#64748b;">{{ $transaction->payment_method }}</td>
                    <td class="tx-date" style="font-size:13px; color:#64748b; white-space:nowrap;">{{ $transaction->transaction_date->format('M d, Y') }}</td>
                    <td class="tx-status">
                        @if($transaction->status === 'Confirmed')
                            <span class="badge badge-success">Confirmed</span>
                        @elseif($transaction->status === 'Pending')
                            <span class="badge badge-warning">Pending</span>
                        @else
                            <span class="badge badge-danger">Cancelled</span>
                        @endif
                    </td>
                    <td class="no-print tx-actions">
                        <div class="tx-action-row">
                            <a href="{{ route('finance.show', $transaction) }}" class="btn-outline btn-sm" title="View" aria-label="View"><i class="fas fa-eye"></i></a>
                            <a href="{{ route('finance.receipt', ['transaction' => $transaction->id]) }}" class="btn-primary btn-sm" style="background:#16a34a;" title="Receipt" aria-label="Receipt" target="_blank"><i class="fas fa-file-pdf"></i></a>
                            <a href="{{ route('finance.receipt.print', $transaction) }}" class="btn-outline btn-sm" title="Print" aria-label="Print" target="_blank"><i class="fas fa-print"></i></a>
                            <a href="{{ route('finance.edit', $transaction) }}" class="btn-primary btn-sm" title="Edit" aria-label="Edit"><i class="fas fa-edit"></i></a>
                            <form method="POST" action="{{ route('finance.destroy', $transaction) }}" onsubmit="return confirm('Delete this transaction?')">
                                @csrf @method('DELETE')
                                <button type="submit" class="btn-danger btn-sm" title="Delete" aria-label="Delete"><i class="fas fa-trash"></i></button>
                            </form>
                        </div>
                    </td>
                </tr>
                @empty
                <tr>
                    <td colspan="8" class="empty-row" style="text-align:center; padding:60px; color:#94a3b8;">
                        <i class="fas fa-money-bill-wave" style="font-size:48px; display:block; margin-bottom:16px;"></i>
                        <div style="font-size:16px; font-weight:600; margin-bottom:8px;">No transactions yet</div>
                        <a href="{{ route('finance.create') }}" class="btn-primary"><i class="fas fa-plus"></i> Record First Transaction</a>
                    </td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if($transactions->hasPages())
    <div id="finance-pagination" style="padding:16px 24px; border-top:1px solid #f1f5f9; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
        <div style="font-size:13px; color:#64748b;">
            Showing {{ $transactions->firstItem() }} to {{ $transactions->lastItem() }} of {{ $transactions->total() }} transactions
        </div>
        {{ $transactions->links() }}
    </div>
    @endif
</div>

<style>
    .tx-action-row { display: flex; gap: 6px; }

    /* Above phone size: keep every column, the action buttons included, inside the card. */
    @media screen and (min-width: 641px) {
        .table-wrap { container-type: inline-size; }
        .tx-cards th, .tx-cards td { padding: 12px 8px; }
        .tx-cards .tx-action-row { display: grid; grid-template-columns: repeat(3, max-content); }
        @container (max-width: 900px) {
            .tx-cards th, .tx-cards td { padding: 10px 3px; }
            .tx-cards th { font-size: 10px; letter-spacing: 0; }
            .tx-cards td, .tx-cards td div { font-size: 12px !important; }
            .tx-cards .tx-payer, .tx-cards .tx-type { overflow-wrap: anywhere; }
            .tx-cards .tx-ref span { font-size: 11px !important; padding: 2px 3px !important; white-space: normal !important; }
            .tx-cards .tx-date { white-space: normal !important; }
            .tx-cards .money { font-size: 12px !important; white-space: normal; }
            .tx-cards .badge { font-size: 11px; padding: 3px 5px; border-radius: 10px; }
            .tx-cards .tx-action-row { grid-template-columns: repeat(2, max-content); gap: 4px; }
            .tx-cards .tx-action-row .btn-sm { padding: 6px 7px; }
        }
    }
    @media (min-width: 641px) and (max-width: 1440px) {
        #finance-header .toolbar { flex-basis: 100%; }
    }

    /* Phone: each transaction is a card — reference + status, payer, type + amount, method + date, actions. */
    @media (max-width: 640px) {
        #finance-filters { padding: 14px 16px !important; }
        .tx-cards tr {
            display: grid !important;
            grid-template-columns: minmax(0, 1fr) auto;
            grid-template-areas:
                "ref status"
                "payer payer"
                "type amount"
                "method date"
                "actions actions";
            gap: 6px 10px; align-items: center;
        }
        .tx-cards .tx-ref { grid-area: ref; }
        .tx-cards .tx-status { grid-area: status; justify-self: end; width: auto !important; }
        .tx-cards .tx-payer { grid-area: payer; }
        .tx-cards .tx-type { grid-area: type; }
        .tx-cards .tx-amount { grid-area: amount; justify-self: end; width: auto !important; }
        .tx-cards .tx-amount .money { font-size: 17px !important; }
        .tx-cards .tx-method { grid-area: method; }
        .tx-cards .tx-date { grid-area: date; justify-self: end; width: auto !important; }
        .tx-cards .tx-actions { grid-area: actions; border-top: 1px solid #f1f5f9 !important; padding-top: 8px !important; margin-top: 2px; }
        .tx-cards .tx-action-row { display: grid; grid-template-columns: repeat(5, 1fr); gap: 6px; }
        .tx-cards .tx-action-row > *, .tx-cards .tx-action-row form > button { width: 100%; justify-content: center; }
        .tx-cards .empty-row { grid-column: 1 / -1; padding: 40px 0 !important; }
        #finance-pagination { padding: 14px 16px !important; }
    }

    @media print {
        .sidebar, .topbar, #finance-filters, #finance-pagination, .no-print { display: none !important; }
        #finance-header > div:last-child { display: none !important; }
        #finance-print-header { display: block !important; }
        #finance-stats { grid-template-columns: repeat(5,1fr) !important; margin-bottom: 14px !important; }
        .stat-card { border: 1px solid #e2e8f0 !important; box-shadow: none !important; padding: 8px !important; }
        .stat-icon { display: none !important; }
        .stat-value { font-size: 13px !important; }
        .stat-label { font-size: 10px !important; }
        .card { box-shadow: none !important; border: none !important; }
        body { background: #fff !important; }

        table.table { width: 100% !important; table-layout: fixed; font-size: 11px; }
        table.table th, table.table td {
            white-space: normal !important;
            word-break: break-word;
            padding: 5px 6px !important;
        }
    }
</style>

@endsection
