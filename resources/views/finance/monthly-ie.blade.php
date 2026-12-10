@extends('layouts.app')
@section('title', 'Monthly Income & Expenditure')
@section('content')
@php
    $names = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    $none = $figures['no_records'];
    // The table's own cell colour and hover background override a row's, so these are set on every cell.
    $band = 'color:#ffffff; background:#1a3c5e;';
    $total = 'color:#1e293b; background:#f1f5f9;';
    $cell = fn (int $m, int $pesewas) => in_array($m, $none, true) ? 'No records' : ($pesewas === 0 ? '-' : number_format($pesewas / 100, 2));
@endphp

<div style="margin-bottom:16px;">
    <a href="{{ route('finance.reports-hub') }}" style="color:#64748b;text-decoration:none;font-size:13px;"><i class="fas fa-arrow-left"></i> Back to Financial Reports</a>
</div>

<div class="card">
    <div class="card-header" style="flex-wrap:wrap; gap:10px;">
        <div class="card-title"><i class="fas fa-table" style="color:#0284c7;margin-right:8px;"></i>Monthly Income &amp; Expenditure — {{ $year }}</div>
        <form method="GET" action="{{ route('finance.monthly-ie') }}" style="display:flex; gap:8px; align-items:center;">
            <label for="year" class="form-label" style="margin:0;">Year</label>
            <input type="number" id="year" name="year" value="{{ $year }}" min="1900" max="2200" class="form-control" style="width:100px;">
            <button type="submit" class="btn-outline btn-sm">Show</button>
            <a href="{{ route('finance.export', ['year' => $year]) }}" class="btn-primary btn-sm"><i class="fas fa-file-excel"></i> Excel</a>
        </form>
    </div>
    <div class="card-body" style="overflow-x:auto;">
        <table class="table" id="monthly-ie" style="min-width:1100px;">
            <thead>
                <tr>
                    <th>Ref</th><th>Particulars</th>
                    @foreach($names as $i => $name)<th style="text-align:right;">{{ $name }}</th>@endforeach
                    <th style="text-align:right;">Total</th>
                </tr>
                <tr data-sources style="font-size:11px; color:#64748b;">
                    <th></th><th>Figures from</th>
                    @foreach(range(1, 12) as $m)
                        <th style="text-align:right; font-weight:400;">{{ ['history' => 'History', 'none' => 'No records', 'live' => 'Ledger'][$figures['sources'][$m]] }}</th>
                    @endforeach
                    <th></th>
                </tr>
            </thead>
            @foreach(['income' => ['A  Income', '#15803d'], 'expense' => ['B  Expenditure', '#b91c1c']] as $key => [$title, $color])
            <tbody data-section="{{ $key }}">
                <tr><td colspan="15" style="font-weight:700; color:{{ $color }}; background:#f8fafc;">{{ $title }}</td></tr>
                @foreach($figures[$key]['rows'] as $row)
                    <tr data-row="{{ $row['ref'] }}">
                        <td>{{ $row['ref'] }}</td><td>{{ $row['label'] }}</td>
                        @foreach(range(1, 12) as $m)<td style="text-align:right;">{{ $cell($m, $row['months'][$m]) }}</td>@endforeach
                        <td style="text-align:right; font-weight:600;">{{ $cell(0, $row['total']) }}</td>
                    </tr>
                @endforeach
                <tr data-row="unclassified"><td></td><td>Unclassified</td>
                    @foreach(range(1, 12) as $m)<td style="text-align:right;">{{ $cell($m, $figures[$key]['unclassified']['months'][$m]) }}</td>@endforeach
                    <td style="text-align:right;">{{ $cell(0, $figures[$key]['unclassified']['total']) }}</td></tr>
                <tr data-row="total-{{ $key }}" style="font-weight:700;"><td style="{{ $total }}"></td><td style="{{ $total }}">TOTAL {{ strtoupper($key === 'income' ? 'income' : 'expenditure') }}</td>
                    @foreach(range(1, 12) as $m)<td style="text-align:right; {{ $total }}">{{ $cell($m, $figures[$key]['months'][$m]) }}</td>@endforeach
                    <td style="text-align:right; {{ $total }}">{{ $cell(0, $figures[$key]['total']) }}</td></tr>
            </tbody>
            @endforeach
            <tbody>
                <tr data-row="balance" style="font-weight:700;"><td style="{{ $band }}">C</td><td style="{{ $band }}">BALANCE</td>
                    @foreach(range(1, 12) as $m)<td style="text-align:right; {{ $band }}">{{ $cell($m, $figures['income']['months'][$m] - $figures['expense']['months'][$m]) }}</td>@endforeach
                    <td style="text-align:right; {{ $band }}">{{ $cell(0, $figures['income']['total'] - $figures['expense']['total']) }}</td></tr>
            </tbody>
        </table>

        <p style="color:#64748b; font-size:12px; margin-top:12px;">
            Harvest Proceeds and Project Offering are shown again under Expenditure (B4, B5), the same as under Income; they are reporting lines only.
            A month marked "No records" has no figures anywhere; it is not zero.
        </p>

        @if($figures['footnotes'])
        <div data-footnotes style="margin-top:12px; font-size:12px; color:#92400e; background:#fffbeb; border:1px solid #fde68a; border-radius:6px; padding:10px 12px;">
            <strong>Counted here, but left out of the Weekly Report totals:</strong>
            @foreach($figures['footnotes'] as $note)
                <div>{{ $note['reference'] }} · {{ $note['date'] }} · {{ $note['account'] }} · GHS {{ number_format($note['amount'] / 100, 2) }} {{ $note['description'] }}</div>
            @endforeach
        </div>
        @endif
    </div>
</div>
@endsection
