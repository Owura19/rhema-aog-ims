@extends('layouts.app')
@section('title', 'History import')
@section('content')

<div style="margin-bottom:16px;">
    <a href="{{ route('finance.reports-hub') }}" style="color:#64748b;text-decoration:none;font-size:13px;"><i class="fas fa-arrow-left"></i> Back to Financial Reports</a>
</div>

@if(session('success'))<div class="alert alert-success" style="display:block;">{{ session('success') }}</div>@endif
@if($errors->any())
    <div class="alert alert-danger" style="display:block;" data-errors>
        @foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach
    </div>
@endif

<div class="card" style="max-width:900px; margin-bottom:20px;">
    <div class="card-header"><div class="card-title"><i class="fas fa-file-import" style="color:#0284c7;margin-right:8px;"></i>Import history figures (Jan to Jun 2026)</div></div>
    <div class="card-body">
        <p style="color:#64748b; font-size:13px; margin-bottom:14px;">
            A CSV with the columns <code>year,month,section,line,sub_line,amount</code>. Leave <code>sub_line</code> empty for the line itself;
            when a line has sub-lines for a month they must add up exactly to it. A line may also have no sub-lines. Harvest Proceeds and Project Offering must be the same under income and expenditure.
            This only stores the figures for the monthly Income &amp; Expenditure report. It creates no transactions, journal entries,
            loan repayments or balances. Type the three totals you expect: the import only goes ahead if the file adds up to them.
        </p>
        <form method="POST" action="{{ route('finance.history.store') }}" enctype="multipart/form-data">
            @csrf
            <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(220px,1fr)); gap:12px; margin-bottom:12px;">
                <div><label class="form-label" for="file">CSV file</label><input type="file" name="file" id="file" class="form-control" required></div>
                <div><label class="form-label" for="label">Label</label><input type="text" name="label" id="label" class="form-control" value="{{ old('label', 'Half-year workbook Jan–Jun 2026') }}" required></div>
                <div><label class="form-label" for="income">Total income (GHS)</label><input type="text" name="income" id="income" class="form-control" value="{{ old('income') }}"></div>
                <div><label class="form-label" for="expense">Total expenditure (GHS)</label><input type="text" name="expense" id="expense" class="form-control" value="{{ old('expense') }}"></div>
                <div><label class="form-label" for="balance">Balance (GHS)</label><input type="text" name="balance" id="balance" class="form-control" value="{{ old('balance') }}"></div>
                <div><label class="form-label" for="confirm">Replace months already imported? Type REPLACE</label><input type="text" name="confirm" id="confirm" class="form-control" autocomplete="off"></div>
            </div>
            <button type="submit" name="action" value="check" class="btn-outline">Check the file</button>
            <button type="submit" name="action" value="import" class="btn-primary">Import</button>
        </form>
    </div>
</div>

@if($check)
<div class="card" style="max-width:900px; margin-bottom:20px;" data-check>
    <div class="card-header"><div class="card-title">What the file adds up to</div></div>
    <div class="card-body">
        @if($check['errors'])
            @foreach($check['errors'] as $error)<div style="color:#b91c1c; font-size:13px;">{{ $error }}</div>@endforeach
        @else
            <div>Income: <strong>{{ number_format($check['income'] / 100, 2) }}</strong> · Expenditure: <strong>{{ number_format($check['expense'] / 100, 2) }}</strong> · Balance: <strong>{{ number_format($check['balance'] / 100, 2) }}</strong>
                ({{ $check['lines'] }} figures, months {{ implode(', ', $check['months']) }})</div>
            @foreach($check['mismatch'] as $m)<div style="color:#b91c1c; font-size:13px;">{{ $m }}</div>@endforeach
            @if(! $check['mismatch'])<div style="color:#15803d; font-size:13px; margin-top:6px;">The file matches the totals you typed. Nothing has been written yet.</div>@endif
        @endif
    </div>
</div>
@endif

<div class="card" style="max-width:900px;">
    <div class="card-header"><div class="card-title">Imports so far</div></div>
    <div class="card-body">
        @forelse($imports as $import)
            <div style="font-size:13px; padding:6px 0; border-bottom:1px solid #f1f5f9;">
                <strong>{{ $import->label }}</strong> · {{ $import->status }} · {{ $import->row_count }} figures ·
                income {{ number_format($import->income_pesewas / 100, 2) }} · expenditure {{ number_format($import->expense_pesewas / 100, 2) }} ·
                {{ $import->imported_at?->format('d M Y H:i') }} by {{ $import->importer?->name ?? '—' }}
            </div>
        @empty
            <p style="color:#94a3b8;">Nothing imported yet.</p>
        @endforelse
    </div>
</div>
@endsection
