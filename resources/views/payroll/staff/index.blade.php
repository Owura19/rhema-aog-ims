@extends('layouts.app')
@section('title', 'Payroll: Staff list')

@section('content')
@include('payroll._tabs', ['active' => 'staff'])

<div class="card">
    <div class="card-header">
        <div class="card-title">{{ $show === 'active' ? 'Staff on the payroll' : 'Inactive staff' }}</div>
        <div style="display:flex; gap:8px;">
            <a href="{{ route('payroll.staff.index', ['show' => $show === 'active' ? 'inactive' : 'active']) }}" class="btn-outline btn-sm">
                {{ $show === 'active' ? 'Show inactive' : 'Show active' }}
            </a>
            <a href="{{ route('payroll.staff.create') }}" class="btn-primary btn-sm"><i class="fas fa-user-plus"></i> Add person</a>
        </div>
    </div>
    <div style="padding:12px 24px; font-size:13px; color:#64748b; border-bottom:1px solid #f1f5f9;">
        <i class="fas fa-lock"></i> Confidential. This list is separate from member records. Bank, SSNIT and TIN numbers are stored encrypted.
        @if($monthlyBasic !== null) Total basic salaries per month: <strong>@cedis($monthlyBasic)</strong>. @endif
    </div>
    <div class="card-body" style="padding:0;">
        <div class="table-wrap">
        <table class="table">
            <thead>
                <tr><th>Name</th><th>Job title</th><th>Category</th><th style="text-align:right;">Basic salary</th><th>Bank / account</th><th>Starts</th><th>Ends</th><th>Missing</th><th style="text-align:right;">Actions</th></tr>
            </thead>
            <tbody>
            @forelse($staff as $person)
                @php
                    $missing = collect([$person->ssnit_no ? null : 'SSNIT no.', $person->tin ? null : 'TIN'])->filter()->implode(', ');
                    $account = (string) $person->bank_account_no;
                @endphp
                <tr>
                    <td style="font-weight:600; color:#1e293b;">{{ $person->full_name }}</td>
                    <td>{{ $person->job_title }}</td>
                    <td>{{ $person->category }}</td>
                    <td style="text-align:right;">@cedis($person->basic_salary)</td>
                    <td>{{ $person->bank_name }}<div style="font-size:12px; color:#64748b;">{{ str_repeat('•', max(0, mb_strlen($account) - 4)) . mb_substr($account, -4) }}</div></td>
                    <td>{{ $person->start_date->format('j M Y') }}</td>
                    <td>{{ $person->end_date?->format('j M Y') ?? '—' }}</td>
                    <td style="font-size:12px; color:#b45309;">{{ $missing }}</td>
                    <td style="text-align:right; white-space:nowrap;">
                        <a href="{{ route('payroll.staff.edit', $person) }}" class="btn-outline btn-sm"><i class="fas fa-edit"></i> Edit</a>
                        <form method="POST" action="{{ route('payroll.staff.toggle-active', $person) }}" style="display:inline;">
                            @csrf @method('PATCH')
                            <button type="submit" class="{{ $person->is_active ? 'btn-danger' : 'btn-accent' }} btn-sm">{{ $person->is_active ? 'Make inactive' : 'Make active' }}</button>
                        </form>
                    </td>
                </tr>
            @empty
                <tr><td colspan="9" style="text-align:center; padding:32px; color:#64748b;">Nobody here yet.</td></tr>
            @endforelse
            </tbody>
        </table>
        </div>
    </div>
</div>
@endsection
