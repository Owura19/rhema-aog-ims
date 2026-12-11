@extends('layouts.app')
@section('title', 'History import')
@section('content')

<div style="margin-bottom:16px;">
    <a href="{{ route('finance.reports-hub') }}" style="color:#64748b;text-decoration:none;font-size:13px;"><i class="fas fa-arrow-left"></i> Back to Financial Reports</a>
</div>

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

@php $g = fn (int $pesewas) => 'GHS ' . number_format($pesewas / 100, 2); @endphp
<div class="card" style="max-width:900px; margin-bottom:20px;" id="reclass">
    <div class="card-header"><div class="card-title"><i class="fas fa-right-left" style="color:#7c3aed;margin-right:8px;"></i>Reclassify the Jan–Jun 2026 surplus (Balance Sheet)</div></div>
    <div class="card-body" style="font-size:13px;">
        <p style="color:#64748b; margin-bottom:12px;">
            Posts ONE journal entry inside equity: Debit 3200 Opening Balance Equity, Credit 3100 Accumulated Fund. Assets, liabilities, total equity and
            Current Period Surplus do not change. No income or expense is posted, no cash moves, and the loan is not touched. Nothing is posted until you press the button.
        </p>

        @if($reclass['active'])
            <div style="margin-bottom:10px;">
                <strong>Posted:</strong> {{ $reclass['active']->reference }} dated {{ $reclass['active']->entry_date->format('d M Y') }} ·
                {{ $g($reclass['posted']) }} moved from 3200 Opening Balance Equity to 3100 Accumulated Fund.
            </div>
            @if($reclass['differs'])
                <div class="alert alert-warning" style="display:block; margin-bottom:10px;" data-reclass-warning>
                    The history figures have changed since this was posted: they now give {{ $g($reclass['current']) }}, but the posted entry stays at {{ $g($reclass['posted']) }}.
                    Nothing was changed. If the posted amount is wrong, reverse it below and post again.
                </div>
            @endif
            <form method="POST" action="{{ route('finance.history.reclass.reverse') }}" style="display:flex; gap:10px; align-items:end; flex-wrap:wrap;">
                @csrf
                <div>
                    <label class="form-label" for="reverse_amount">Type the posted amount to reverse it (GHS)</label>
                    <input type="text" name="amount" id="reverse_amount" class="form-control" autocomplete="off" required>
                </div>
                <button type="submit" class="btn-outline">Reverse the entry</button>
            </form>
            <p style="color:#94a3b8; font-size:12px; margin-top:8px;">A reversal posts the opposite entry dated today. Both entries stay in the journal; nothing is deleted.</p>
        @else
            @if($reclass['problem'])
                <div style="color:#b45309;">{{ $reclass['problem'] }}</div>
            @else
                <table style="width:100%; max-width:640px; margin-bottom:10px;">
                    <tr style="color:#94a3b8; font-size:12px;"><td></td><td style="text-align:right;">Now</td><td style="text-align:right;">After posting</td></tr>
                    <tr><td>3200 Opening Balance Equity</td><td style="text-align:right;">{{ $g($reclass['before']['3200']) }}</td><td style="text-align:right;">{{ $g($reclass['after']['3200']) }}</td></tr>
                    <tr><td>3100 Accumulated Fund</td><td style="text-align:right;">{{ $g($reclass['before']['3100']) }}</td><td style="text-align:right;">{{ $g($reclass['after']['3100']) }}</td></tr>
                </table>
                <div style="margin-bottom:10px;">
                    Amount: <strong>{{ $g($reclass['current']) }}</strong> (the imported Jan–Jun 2026 surplus) · Entry date:
                    <strong>{{ \Carbon\Carbon::parse($reclass['date'])->format('d M Y') }}</strong> (the date of the opening balances)
                </div>
                <form method="POST" action="{{ route('finance.history.reclass') }}" style="display:flex; gap:10px; align-items:end; flex-wrap:wrap;">
                    @csrf
                    <div>
                        <label class="form-label" for="reclass_amount">Type the amount to confirm (GHS)</label>
                        <input type="text" name="amount" id="reclass_amount" class="form-control" autocomplete="off" required>
                    </div>
                    <button type="submit" class="btn-primary">Post the entry</button>
                </form>
                <p style="color:#94a3b8; font-size:12px; margin-top:8px;">Only one entry can be posted. To correct it, reverse it and post again.</p>
            @endif
        @endif
    </div>
</div>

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
