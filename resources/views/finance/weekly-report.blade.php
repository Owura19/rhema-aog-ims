@extends('layouts.app')
@section('title', 'Weekly Report')
@section('content')

<div style="margin-bottom:16px;">
    <a href="{{ route('finance.reports-hub') }}" style="color:#64748b;text-decoration:none;font-size:13px;"><i class="fas fa-arrow-left"></i> Back to Financial Reports</a>
</div>

@if($errors->any())
    <div class="alert alert-danger">
        @foreach($errors->all() as $error)
            <div>{{ $error }}</div>
        @endforeach
    </div>
@endif

<!-- Date range and title -->
<div class="card" style="margin-bottom:20px;">
    <div class="card-body">
        <div class="filter-bar" style="margin-bottom:14px;">
            @foreach($periods as $label => [$start, $end])
                <a href="{{ route('finance.weekly-report', ['from' => $start, 'to' => $end]) }}"
                   class="{{ $from === $start && $to === $end ? 'btn-primary' : 'btn-outline' }}">{{ $label }}</a>
            @endforeach
        </div>
        <form method="GET" action="{{ route('finance.weekly-report') }}" class="filter-bar" style="align-items:flex-end;">
            <div>
                <label class="form-label">From</label>
                <input type="date" name="from" value="{{ old('from', $from) }}" class="form-control" required>
            </div>
            <div>
                <label class="form-label">To</label>
                <input type="date" name="to" value="{{ old('to', $to) }}" class="form-control" required>
            </div>
            <div style="flex:1; min-width:260px;">
                <label class="form-label">Title line</label>
                <input type="text" name="title" value="{{ old('title', $title) }}" maxlength="150" class="form-control">
                <input type="hidden" name="auto_title" value="{{ $autoTitle }}">
            </div>
            <div>
                <button type="submit" class="btn-primary"><i class="fas fa-filter"></i> Generate</button>
            </div>
        </form>
    </div>
</div>

@if($problem)
    <div class="alert alert-danger">{{ $problem }}</div>
@else

@php
    $checks = $report['checks'];
    $day = fn (string $date) => \Carbon\Carbon::parse($date)->format('d M Y');
    $money = fn (float $amount) => number_format($amount, 2);
@endphp

<div style="max-width:1000px; margin:0 auto;">

    @if($analysis['differences'])
        <div class="alert alert-danger" style="display:block;" data-reconciliation>
            <strong><i class="fas fa-triangle-exclamation"></i> The Analysis does not agree with the Weekly Returns. Do not sign this report yet.</strong>
            @foreach($analysis['differences'] as $difference)
                <div>{{ $difference['what'] }}: analysis GHS {{ $money($difference['analysis']) }}, returns GHS {{ $money($difference['page_one']) }}</div>
            @endforeach
        </div>
    @endif

    @if($bank['assumed_zero'])
        <div class="alert alert-warning" style="display:block;" data-opening-warning>
            <strong><i class="fas fa-triangle-exclamation"></i> No opening balance is saved for these accounts, so 0.00 is used:</strong>
            {{ implode(', ', $bank['assumed_zero']) }}.
        </div>
    @endif

    <!-- Checks: shown first so the entries can be fixed before printing. They never block the report. -->
    @if(array_filter($checks))
        <div class="alert alert-warning" style="display:block;">
            <strong><i class="fas fa-triangle-exclamation"></i> Please check these entries before printing.</strong>
            The report below is still shown.
        </div>
    @endif

    @foreach([
        'no_ledger_entry' => ['Entries with no ledger posting', 'These confirmed transactions are NOT in the report. Open each one and choose the cash or bank account it went into or came from.'],
        'income_on_expense_account' => ['Income recorded on expense accounts', 'These are income entries posted to an expense account. Check the account on each one.'],
        'payments_on_income_account' => ['Payments recorded on income accounts', 'This money is shown as paid out of an income account. Check the account on each one.'],
    ] as $key => [$heading, $help])
        @if($checks[$key])
            <div class="card" style="margin-bottom:16px;" data-check="{{ $key }}">
                <div class="card-header"><div class="card-title">{{ $heading }} ({{ count($checks[$key]) }})</div></div>
                <div class="card-body">
                    <p style="color:#854d0e; font-size:13px; margin-bottom:10px;">{{ $help }}</p>
                    <div class="table-wrap">
                    <table class="table table-cards" style="width:100%; margin:0;">
                        <thead><tr><th>Date</th><th>Reference</th><th>Account</th><th style="text-align:right;">Amount (GHS)</th></tr></thead>
                        <tbody>
                            @foreach($checks[$key] as $entry)
                            <tr>
                                <td data-label="Date">{{ $day($entry['date']) }}</td>
                                <td data-label="Reference">@include('finance.partials.weekly-entry-link', ['entry' => $entry])</td>
                                <td data-label="Account">{{ $entry['account_code'] ? $entry['account_code'] . ' — ' . $entry['account_name'] : 'No account' }}</td>
                                <td data-label="Amount (GHS)" class="money" style="text-align:right;">{{ $money($entry['amount']) }}</td>
                            </tr>
                            @endforeach
                        </tbody>
                    </table>
                    </div>
                </div>
            </div>
        @endif
    @endforeach

    @if($checks['outside_accounts'])
        <div class="card" style="margin-bottom:16px;" data-check="outside_accounts">
            <div class="card-header"><div class="card-title">Money in accounts outside the church's accounts</div></div>
            <div class="card-body">
                <p style="color:#854d0e; font-size:13px; margin-bottom:10px;">These cash or bank accounts are not among the church's accounts. Check that each entry used the right account.</p>
                @foreach($checks['outside_accounts'] as $outside)
                    <div style="font-weight:700; color:#1e293b; margin:12px 0 6px;">
                        {{ $outside['account_code'] }} — {{ $outside['account_name'] }}:
                        <span class="money">in GHS {{ $money($outside['money_in']) }}</span>,
                        <span class="money">out GHS {{ $money($outside['money_out']) }}</span>
                    </div>
                    <div class="table-wrap">
                    <table class="table table-cards" style="width:100%; margin:0;">
                        <thead><tr><th>Date</th><th>Reference</th><th style="text-align:right;">In (GHS)</th><th style="text-align:right;">Out (GHS)</th></tr></thead>
                        <tbody>
                            @foreach($outside['entries'] as $entry)
                            <tr>
                                <td data-label="Date">{{ $day($entry['date']) }}</td>
                                <td data-label="Reference">@include('finance.partials.weekly-entry-link', ['entry' => $entry])</td>
                                <td data-label="In (GHS)" class="money" style="text-align:right;">{{ $money($entry['money_in']) }}</td>
                                <td data-label="Out (GHS)" class="money" style="text-align:right;">{{ $money($entry['money_out']) }}</td>
                            </tr>
                            @endforeach
                        </tbody>
                    </table>
                    </div>
                @endforeach
            </div>
        </div>
    @endif

    <div class="toolbar" style="justify-content:flex-end; margin-bottom:14px;">
        <a href="{{ route('finance.weekly-report.pdf', ['from' => $from, 'to' => $to, 'title' => $title]) }}" class="btn-primary toolbar-main">
            <i class="fas fa-file-pdf"></i> Download PDF
        </a>
    </div>

    <!-- Cover Note -->
    <div class="card" id="weekly-cover">
        <div class="card-body">
            @include('finance.partials.weekly-headings', ['page' => 'cover'])
            @include('finance.partials.weekly-cover')
        </div>
    </div>

    <!-- Bank Deposits & Balances -->
    <div class="card" id="weekly-bank" style="margin-top:20px;">
        <div class="card-body">
            @include('finance.partials.weekly-headings', ['page' => 'bank'])
            @include('finance.partials.weekly-bank', ['size' => '13px', 'signatures' => false])
            <p data-bank-note style="color:#64748b; font-size:12px; margin-top:10px;">Balance is what each account should hold if every week's net is banked. It may differ from the bank statement.</p>
        </div>
    </div>

    <!-- Analysis -->
    <div class="card" id="weekly-analysis" style="margin-top:20px;">
        <div class="card-body">
            @include('finance.partials.weekly-analysis', ['size' => '13px'])
        </div>
    </div>

    <!-- Weekly Returns -->
    <div class="card" id="weekly-returns" style="margin-top:20px;">
        <div class="card-body">
            @include('finance.partials.weekly-headings', ['page' => 'returns'])

            <table style="width:100%; border-collapse:collapse; font-size:14px;">
                <thead>
                    <tr>
                        <th></th>
                        <th style="text-align:left; padding:4px 8px;">NOTES</th>
                        <th style="text-align:right; padding:4px 0;">GHS</th>
                    </tr>
                </thead>
                @foreach(['receipts' => ['RECEIPTS', 'TOTAL RECEIPTS', 'total_receipts'], 'payments' => ['PAYMENTS', 'TOTAL PAYMENTS', 'total_payments']] as $side => [$heading, $totalLabel, $totalKey])
                    <tbody data-side="{{ $side }}">
                        <tr><td colspan="3" style="font-weight:800; padding:12px 0 6px;">{{ $heading }}</td></tr>
                        @forelse($report[$side] as $line)
                            <tr style="border-bottom:1px solid #f1f5f9;">
                                <td style="padding:6px 8px 6px 0;">{{ $line['label'] }}</td>
                                <td style="padding:6px 8px;"><a href="#note-{{ $line['note'] }}">{{ $line['note'] }}</a></td>
                                <td class="money" style="text-align:right; padding:6px 0;">{{ $money($line['amount']) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="3" style="color:#94a3b8; padding:6px 0;">No {{ $side }} in this period.</td></tr>
                        @endforelse
                        <tr style="border-top:2px solid #1a3c5e; font-weight:800;">
                            <td colspan="2" style="padding:8px 8px 8px 0;">{{ $totalLabel }}</td>
                            <td class="money" style="text-align:right; padding:8px 0;">{{ $money($report[$totalKey]) }}</td>
                        </tr>
                    </tbody>
                @endforeach
                <tfoot>
                    <tr style="border-top:3px double #1a3c5e; border-bottom:3px double #1a3c5e; font-weight:800;">
                        <td colspan="2" style="padding:10px 8px 10px 0;">CASH &amp; CASH EQUIVALENT</td>
                        <td class="money" style="text-align:right; padding:10px 0; color:{{ $report['balance'] < 0 ? '#dc2626' : '#1a3c5e' }};">{{ $money($report['balance']) }}</td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>

    <!-- Notes to Weekly Returns -->
    <div class="card" id="weekly-notes" style="margin-top:20px;">
        <div class="card-body">
            @include('finance.partials.weekly-headings', ['page' => 'notes'])

            @foreach(['receipts' => 'Giver', 'payments' => 'Paid to'] as $side => $who)
                @foreach($report[$side] as $line)
                    <section id="note-{{ $line['note'] }}" data-note="{{ $line['note'] }}" style="margin-top:22px;">
                        <div style="font-weight:800; color:#1a3c5e; text-transform:uppercase; margin-bottom:6px;">{{ $line['note'] }} &nbsp;{{ $line['label'] }}</div>

                        @if($line['key'] === 'tithes')
                            {{-- As in the workbook: the split and the total. The entries open on request. --}}
                            <table style="width:100%; border-collapse:collapse; font-size:14px;">
                                <tr><td style="padding:5px 0;">80%</td><td class="money" style="text-align:right;">{{ $money($report['tithe']['eighty']) }}</td></tr>
                                <tr><td style="padding:5px 0;">20%</td><td class="money" style="text-align:right;">{{ $money($report['tithe']['twenty']) }}</td></tr>
                                <tr style="border-top:2px solid #1a3c5e; font-weight:800;"><td style="padding:7px 0;">TOTAL</td><td class="money" style="text-align:right;">{{ $money($report['tithe']['total']) }}</td></tr>
                            </table>
                            <details style="margin-top:6px;">
                                <summary style="cursor:pointer; font-size:13px; color:#2563eb;">Show the entries ({{ count($line['rows']) }})</summary>
                                @include('finance.partials.weekly-note-entries', ['rows' => $line['rows'], 'who' => $who, 'total' => null])
                            </details>
                        @else
                            @if($line['breakdown'])
                                <table style="width:100%; border-collapse:collapse; font-size:14px; margin-bottom:8px;">
                                    @foreach($line['breakdown'] as $part)
                                        <tr><td style="padding:4px 0;">{{ $part['account_name'] }}</td><td class="money" style="text-align:right;">{{ $money($part['amount']) }}</td></tr>
                                    @endforeach
                                </table>
                            @endif
                            @include('finance.partials.weekly-note-entries', ['rows' => $line['rows'], 'who' => $who, 'total' => $line['amount'], 'totalLabel' => \App\Services\WeeklyReport\WeeklyReport::totalLabel($line)])
                        @endif
                    </section>
                @endforeach
            @endforeach

            @if(! $report['receipts'] && ! $report['payments'])
                <p style="color:#94a3b8; text-align:center; padding:20px 0;">No entries in this period, so there are no notes.</p>
            @endif
        </div>
    </div>

</div>
@endif
@endsection
