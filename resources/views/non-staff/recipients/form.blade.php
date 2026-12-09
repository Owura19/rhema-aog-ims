@extends('layouts.app')
@section('title', $person->exists ? 'Edit recipient' : 'Add recipient')

@section('content')
@include('payroll._tabs', ['active' => 'recipients'])

<div class="card" style="max-width:640px;">
    <div class="card-header">
        <div class="card-title">{{ $person->exists ? 'Edit ' . $person->name : 'Add a non-staff recipient' }}</div>
        <a href="{{ route('non-staff.recipients.index') }}" class="btn-outline btn-sm"><i class="fas fa-arrow-left"></i> Back</a>
    </div>
    <div class="card-body">
        <form method="POST" action="{{ $person->exists ? route('non-staff.recipients.update', $person) : route('non-staff.recipients.store') }}" autocomplete="off">
            @csrf
            @if($person->exists) @method('PUT') @endif

            @foreach([
                ['name', 'Name'], ['role_description', 'Role / description'], ['bank_name', 'Bank name'], ['bank_account_no', 'Bank account number'],
            ] as [$field, $label])
                <div style="margin-bottom:16px;">
                    <label class="form-label">{{ $label }} <span style="color:#ef4444;">*</span></label>
                    <input type="text" name="{{ $field }}" value="{{ old($field, $person->{$field}) }}" class="form-control @error($field) is-invalid @enderror" required>
                    @error($field) <div class="invalid-feedback">{{ $message }}</div> @enderror
                </div>
            @endforeach

            <div style="margin-bottom:16px;">
                <label class="form-label">Monthly allowance (GH₵) <span style="color:#ef4444;">*</span></label>
                <input type="text" inputmode="decimal" name="monthly_allowance" value="{{ old('monthly_allowance', $person->monthly_allowance) }}" class="form-control @error('monthly_allowance') is-invalid @enderror" required>
                @error('monthly_allowance') <div class="invalid-feedback">{{ $message }}</div> @enderror
                <div style="font-size:12px; color:#64748b; margin-top:4px;">Paid in full every month: no tax and no deductions.</div>
            </div>

            <div style="margin-bottom:24px;">
                <label style="display:flex; gap:8px; align-items:center;">
                    <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $person->is_active ?? true))> Active (included in monthly runs)
                </label>
            </div>

            <button type="submit" class="btn-primary"><i class="fas fa-save"></i> Save</button>
        </form>
    </div>
</div>
@endsection
