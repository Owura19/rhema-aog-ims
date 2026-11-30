@extends('layouts.app')
@section('title', 'Opening Balances')
@section('content')

<div style="margin-bottom:16px;">
    <a href="{{ route('finance.reports-hub') }}" style="color:#64748b;text-decoration:none;font-size:13px;"><i class="fas fa-arrow-left"></i> Back to Financial Reports</a>
</div>

@if($errors->any())
    <div class="alert alert-danger" style="display:block;">
        @foreach($errors->all() as $error)
            <div>{{ $error }}</div>
        @endforeach
    </div>
@endif

<div class="card" style="max-width:900px;">
    <div class="card-header"><div class="card-title"><i class="fas fa-scale-balanced" style="color:#0284c7;margin-right:8px;"></i>Balances brought forward</div></div>
    <div class="card-body">
        <p style="color:#64748b; font-size:13px; margin-bottom:16px;">
            Enter what each account held on the "As at" date, in GHS. One date applies to every account.
            Leave an amount blank or 0 for no opening balance; clearing a saved amount removes it.
            These figures are not counted as receipts or payments.
        </p>

        @if($accounts->isEmpty())
            <p style="color:#94a3b8;">There are no cash or bank accounts under CURRENT ASSETS (1000) yet.</p>
        @else
        <form method="POST" action="{{ route('finance.opening-balances.update') }}">
            @csrf
            @method('PUT')

            <div style="max-width:260px; margin-bottom:16px;">
                <label class="form-label" for="as_at">As at <span style="color:red;">*</span></label>
                <input type="date" name="as_at" id="as_at" value="{{ old('as_at', $asAt) }}" class="form-control {{ $errors->has('as_at') ? 'is-invalid' : '' }}" required>
            </div>

            <div class="table-wrap">
            <table class="table table-cards" style="width:100%; margin:0;">
                <thead>
                    <tr><th>Account</th><th style="text-align:right;">Saved (GHS)</th><th style="width:220px;">Opening balance (GHS)</th></tr>
                </thead>
                <tbody>
                    @foreach($accounts as $account)
                        @php($saved = $current[$account->id] ?? null)
                        <tr data-account="{{ $account->code }}">
                            <td data-label="Account">
                                {{ $account->code }} — {{ $account->name }}
                                @unless($account->is_active)<span class="badge badge-gray">inactive</span>@endunless
                            </td>
                            <td data-label="Saved (GHS)" class="money" style="text-align:right;">
                                @if($saved)
                                    {{ number_format($saved['pesewas'] / 100, 2) }}
                                    <div style="color:#94a3b8; font-size:12px;">as at {{ \Carbon\Carbon::parse($saved['date'])->format('d M Y') }}</div>
                                @else
                                    <span style="color:#94a3b8;">—</span>
                                @endif
                            </td>
                            <td data-label="Opening balance (GHS)">
                                <input type="number" step="0.01" min="0" name="amounts[{{ $account->id }}]" inputmode="decimal"
                                       value="{{ old('amounts.' . $account->id, $saved ? number_format($saved['pesewas'] / 100, 2, '.', '') : '') }}"
                                       class="form-control {{ $errors->has('amounts.' . $account->id) ? 'is-invalid' : '' }}"
                                       aria-label="Opening balance for {{ $account->code }} {{ $account->name }}">
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            </div>

            <div style="margin-top:18px;">
                <button type="submit" class="btn-primary"><i class="fas fa-save"></i> Save Opening Balances</button>
            </div>
        </form>
        @endif
    </div>
</div>
@endsection
