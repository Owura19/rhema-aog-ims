@extends('layouts.app')
@section('title', 'Payroll: Rates and bands')

@section('content')
@include('payroll._tabs', ['active' => 'settings'])

@php $label = fn ($d) => $d->format('j F Y'); @endphp

<div class="alert alert-warning" style="margin-bottom:16px;">
    <i class="fas fa-triangle-exclamation"></i>
    Nothing here is built in. Enter the official SSNIT and GRA figures yourself. A month's payroll uses the rates and bands with the
    latest "effective from" date on or before the 1st of that month, and a run cannot be finalised until both are in force.
</div>

@if($errors->any())
    <div class="alert alert-danger" style="margin-bottom:16px;">
        <ul style="margin:0; padding-left:18px;">@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
    </div>
@endif

<div class="card" style="margin-bottom:20px;">
    <div class="card-header"><div class="card-title">Payroll start month</div></div>
    <div class="card-body">
        <form method="POST" action="{{ route('payroll.settings.start-month') }}" style="display:flex; gap:10px; align-items:end; flex-wrap:wrap;">
            @csrf @method('PUT')
            <div>
                <label class="form-label">First month that can be paid</label>
                <input type="month" name="start_month" value="{{ old('start_month', $startMonth) }}" class="form-control" required>
            </div>
            <button class="btn-primary btn-sm" type="submit">Save</button>
        </form>
        <div style="font-size:12px; color:#64748b; margin-top:6px;">No payroll run can be created for an earlier month. Currently {{ date('F Y', strtotime($startMonth . '-01')) }}.</div>
    </div>
</div>

<div class="card" style="margin-bottom:20px;">
    <div class="card-header"><div class="card-title">SSNIT rates and insurable earnings</div></div>
    <div class="card-body" style="padding:0;">
        <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Effective from</th><th>Employee %</th><th>Employer %</th><th>Tier 1 %</th><th>Tier 2 %</th><th>Min insurable</th><th>Max insurable</th><th>Note</th><th></th></tr></thead>
            <tbody>
            @forelse($rateSets as $set)
                <tr>
                    <td style="font-weight:600;">{{ $label($set->effective_from) }}</td>
                    <td>{{ rtrim(rtrim($set->ssnit_employee_pct, '0'), '.') }}</td>
                    <td>{{ rtrim(rtrim($set->ssnit_employer_pct, '0'), '.') }}</td>
                    <td>{{ rtrim(rtrim($set->tier1_pct, '0'), '.') }}</td>
                    <td>{{ rtrim(rtrim($set->tier2_pct, '0'), '.') }}</td>
                    <td>{{ $set->ssnit_min_insurable === null ? 'no minimum' : number_format((float) $set->ssnit_min_insurable, 2) }}</td>
                    <td>{{ $set->ssnit_max_insurable === null ? 'no cap' : number_format((float) $set->ssnit_max_insurable, 2) }}</td>
                    <td>{{ $set->note }}</td>
                    <td style="text-align:right;">
                        @if(in_array($set->id, $usedRates, true))
                            <span class="badge badge-gray">Used by a finalised run</span>
                        @else
                            <form method="POST" action="{{ route('payroll.settings.rates.destroy', $set) }}" style="display:inline;" onsubmit="return confirm('Delete these SSNIT rates?');">
                                @csrf @method('DELETE')
                                <button class="btn-danger btn-sm" type="submit"><i class="fas fa-trash"></i></button>
                            </form>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="9" style="text-align:center; padding:24px; color:#b45309;">No SSNIT rates yet: no month can be finalised until you add them.</td></tr>
            @endforelse
            </tbody>
        </table>
        </div>
        <form method="POST" action="{{ route('payroll.settings.rates.store') }}" style="padding:16px 24px; border-top:1px solid #f1f5f9;">
            @csrf
            <div style="font-weight:600; margin-bottom:10px;">Add rates</div>
            <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(150px, 1fr)); gap:12px;">
                <div><label class="form-label">Effective from</label><input type="date" name="effective_from" value="{{ old('effective_from') }}" class="form-control" required></div>
                <div><label class="form-label">Employee %</label><input type="text" inputmode="decimal" name="ssnit_employee_pct" value="{{ old('ssnit_employee_pct') }}" class="form-control" required></div>
                <div><label class="form-label">Employer %</label><input type="text" inputmode="decimal" name="ssnit_employer_pct" value="{{ old('ssnit_employer_pct') }}" class="form-control" required></div>
                <div><label class="form-label">Tier 1 %</label><input type="text" inputmode="decimal" name="tier1_pct" value="{{ old('tier1_pct') }}" class="form-control" required></div>
                <div><label class="form-label">Tier 2 %</label><input type="text" inputmode="decimal" name="tier2_pct" value="{{ old('tier2_pct') }}" class="form-control" required></div>
                <div><label class="form-label">Min insurable (optional)</label><input type="text" inputmode="decimal" name="ssnit_min_insurable" value="{{ old('ssnit_min_insurable') }}" class="form-control"></div>
                <div><label class="form-label">Max insurable (optional)</label><input type="text" inputmode="decimal" name="ssnit_max_insurable" value="{{ old('ssnit_max_insurable') }}" class="form-control"></div>
                <div><label class="form-label">Note</label><input type="text" name="note" value="{{ old('note') }}" class="form-control" maxlength="255"></div>
            </div>
            <div style="font-size:12px; color:#64748b; margin-top:8px;">Tier 1 + Tier 2 must equal Employee + Employer. Leave min and max empty for no limit.</div>
            <button class="btn-primary btn-sm" type="submit" style="margin-top:10px;">Add rates</button>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-header"><div class="card-title">Monthly PAYE bands</div></div>
    <div class="card-body" style="padding:0;">
        <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Effective from</th><th>Bands (next width at rate)</th><th>Note</th><th></th></tr></thead>
            <tbody>
            @forelse($bandSets as $set)
                <tr>
                    <td style="font-weight:600; white-space:nowrap;">{{ $label($set->effective_from) }}</td>
                    <td>
                        @foreach($set->bands as $band)
                            <div>{{ $band->band_width === null ? 'Everything above' : 'Next ' . number_format((float) $band->band_width, 2) }}
                                at {{ rtrim(rtrim($band->rate_pct, '0'), '.') ?: '0' }}%</div>
                        @endforeach
                    </td>
                    <td>{{ $set->note }}</td>
                    <td style="text-align:right;">
                        @if(in_array($set->id, $usedBands, true))
                            <span class="badge badge-gray">Used by a finalised run</span>
                        @else
                            <form method="POST" action="{{ route('payroll.settings.bands.destroy', $set) }}" style="display:inline;" onsubmit="return confirm('Delete these PAYE bands?');">
                                @csrf @method('DELETE')
                                <button class="btn-danger btn-sm" type="submit"><i class="fas fa-trash"></i></button>
                            </form>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="4" style="text-align:center; padding:24px; color:#b45309;">No PAYE bands yet: no month can be finalised until you add them.</td></tr>
            @endforelse
            </tbody>
        </table>
        </div>
        <form method="POST" action="{{ route('payroll.settings.bands.store') }}" style="padding:16px 24px; border-top:1px solid #f1f5f9;">
            @csrf
            <div style="font-weight:600; margin-bottom:10px;">Add a set of bands</div>
            <div style="max-width:220px; margin-bottom:12px;"><label class="form-label">Effective from</label><input type="date" name="effective_from" value="{{ old('effective_from') }}" class="form-control" required></div>
            <div style="display:grid; grid-template-columns:60px 1fr 1fr; gap:8px; max-width:520px; align-items:center;">
                <div style="font-size:12px; color:#64748b;">Band</div><div style="font-size:12px; color:#64748b;">Width (next GH₵)</div><div style="font-size:12px; color:#64748b;">Rate %</div>
                @for($i = 0; $i < $bandRows; $i++)
                    <div>{{ $i + 1 }}</div>
                    <input type="text" inputmode="decimal" name="bands[{{ $i }}][width]" value="{{ old("bands.$i.width") }}" class="form-control" placeholder="{{ $i === 0 ? 'e.g. first band width' : '' }}">
                    <input type="text" inputmode="decimal" name="bands[{{ $i }}][rate]" value="{{ old("bands.$i.rate") }}" class="form-control">
                @endfor
            </div>
            <div style="font-size:12px; color:#64748b; margin-top:8px;">Fill the rows you need, top to bottom. The first band is the tax-free amount at 0%. Leave the <strong>last</strong> band's width empty: it covers all income above the others.</div>
            <div style="margin-top:12px;"><label class="form-label">Note</label><input type="text" name="note" value="{{ old('note') }}" class="form-control" style="max-width:520px;" maxlength="255"></div>
            <button class="btn-primary btn-sm" type="submit" style="margin-top:10px;">Add bands</button>
        </form>
    </div>
</div>
@endsection
