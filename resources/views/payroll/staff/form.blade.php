@extends('layouts.app')
@section('title', $person->exists ? 'Edit payroll person' : 'Add payroll person')

@section('content')
@include('payroll._tabs', ['active' => 'staff'])

@php
    $field = fn ($name, $default = '') => old($name, $person->{$name} ?? $default);
    $date = fn ($name) => old($name, $person->{$name}?->format('Y-m-d'));
@endphp

<div class="card" style="max-width:720px;">
    <div class="card-header">
        <div class="card-title">{{ $person->exists ? 'Edit ' . $person->full_name : 'Add a person to the payroll' }}</div>
        <a href="{{ route('payroll.staff.index') }}" class="btn-outline btn-sm"><i class="fas fa-arrow-left"></i> Back</a>
    </div>
    <div class="card-body">
        <form method="POST" action="{{ $person->exists ? route('payroll.staff.update', $person) : route('payroll.staff.store') }}" autocomplete="off">
            @csrf
            @if($person->exists) @method('PUT') @endif

            @foreach([
                ['full_name', 'Full name', 'text', true],
                ['job_title', 'Job title', 'text', true],
            ] as [$name, $label, $type, $required])
                <div style="margin-bottom:16px;">
                    <label class="form-label">{{ $label }} @if($required)<span style="color:#ef4444;">*</span>@endif</label>
                    <input type="{{ $type }}" name="{{ $name }}" value="{{ $field($name) }}" class="form-control @error($name) is-invalid @enderror" @required($required)>
                    @error($name) <div class="invalid-feedback">{{ $message }}</div> @enderror
                </div>
            @endforeach

            <div style="margin-bottom:16px;">
                <label class="form-label">Category <span style="color:#ef4444;">*</span></label>
                <select name="category" class="form-control @error('category') is-invalid @enderror" required>
                    <option value="">— Select —</option>
                    @foreach($categories as $category)
                        <option value="{{ $category }}" @selected($field('category') === $category)>{{ $category }}</option>
                    @endforeach
                </select>
                @error('category') <div class="invalid-feedback">{{ $message }}</div> @enderror
            </div>

            <div style="margin-bottom:16px;">
                <label class="form-label">Basic monthly salary (GH₵) <span style="color:#ef4444;">*</span></label>
                <input type="text" inputmode="decimal" name="basic_salary" value="{{ $field('basic_salary') }}" class="form-control @error('basic_salary') is-invalid @enderror" required>
                @error('basic_salary') <div class="invalid-feedback">{{ $message }}</div> @enderror
                <div style="font-size:12px; color:#64748b; margin-top:4px;">Basic salary only: no allowances, bonuses or other deductions. A full month is paid, never prorated.</div>
            </div>

            @foreach([
                ['bank_name', 'Bank name', true],
                ['bank_account_no', 'Bank account number', true],
                ['ssnit_no', 'SSNIT number', false],
                ['tin', 'TIN', false],
            ] as [$name, $label, $required])
                <div style="margin-bottom:16px;">
                    <label class="form-label">{{ $label }} @if($required)<span style="color:#ef4444;">*</span>@endif</label>
                    <input type="text" name="{{ $name }}" value="{{ $field($name) }}" class="form-control @error($name) is-invalid @enderror" @required($required)>
                    @error($name) <div class="invalid-feedback">{{ $message }}</div> @enderror
                </div>
            @endforeach

            <div style="display:grid; grid-template-columns:1fr 1fr; gap:16px; margin-bottom:16px;">
                <div>
                    <label class="form-label">Start date <span style="color:#ef4444;">*</span></label>
                    <input type="date" name="start_date" value="{{ $date('start_date') }}" class="form-control @error('start_date') is-invalid @enderror" required>
                    @error('start_date') <div class="invalid-feedback">{{ $message }}</div> @enderror
                </div>
                <div>
                    <label class="form-label">End date (if they leave)</label>
                    <input type="date" name="end_date" value="{{ $date('end_date') }}" class="form-control @error('end_date') is-invalid @enderror">
                    @error('end_date') <div class="invalid-feedback">{{ $message }}</div> @enderror
                    <div style="font-size:12px; color:#64748b; margin-top:4px;">Paid in full for the month the end date falls in; left out of later months.</div>
                </div>
            </div>

            <div style="margin-bottom:24px;">
                <label style="display:flex; gap:8px; align-items:center;">
                    <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $person->is_active ?? true))> Active (included in payroll runs)
                </label>
            </div>

            <button type="submit" class="btn-primary"><i class="fas fa-save"></i> Save</button>
        </form>
    </div>
</div>
@endsection
