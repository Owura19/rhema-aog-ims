@extends('layouts.app')
@section('title', 'Non-staff emoluments')

@section('content')
@include('payroll._tabs', ['active' => 'nonstaff'])

<div class="card" style="margin-bottom:20px;">
    <div class="card-header"><div class="card-title">Start a month's allowances</div></div>
    <div class="card-body">
        <form method="POST" action="{{ route('non-staff.runs.store') }}" style="display:flex; gap:10px; align-items:end; flex-wrap:wrap;">
            @csrf
            <div>
                <label class="form-label">Month</label>
                <input type="month" name="period" value="{{ old('period', $suggest) }}" class="form-control @error('period') is-invalid @enderror" required>
            </div>
            <button class="btn-primary btn-sm" type="submit"><i class="fas fa-plus"></i> Create draft</button>
        </form>
        @error('period') <div style="color:#b91c1c; font-size:13px; margin-top:8px;">{{ $message }}</div> @enderror
        <div style="font-size:12px; color:#64748b; margin-top:6px;">This is separate from staff payroll and posts nothing to the finance ledger: enter the expense in Finance yourself.</div>
    </div>
</div>

<div class="card">
    <div class="card-header"><div class="card-title">Non-staff runs</div></div>
    <div class="card-body" style="padding:0;">
        <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Month</th><th>Status</th><th style="text-align:right;">Total</th><th>Prepared by</th><th>Finalised</th><th></th></tr></thead>
            <tbody>
            @forelse($runs as $run)
                <tr>
                    <td style="font-weight:600;">{{ $run->monthLabel() }}</td>
                    <td><span class="badge {{ $run->isFinalised() ? 'badge-success' : 'badge-warning' }}">{{ ucfirst($run->status) }}</span></td>
                    <td style="text-align:right;">@cedis($run->total)</td>
                    <td>{{ $run->creator?->name ?? '—' }}</td>
                    <td>{{ $run->finalised_at ? $run->finalised_at->format('j M Y H:i') . ' by ' . ($run->finaliser?->name ?? '—') : '—' }}</td>
                    <td style="text-align:right;"><a href="{{ route('non-staff.runs.show', $run) }}" class="btn-outline btn-sm">Open</a></td>
                </tr>
            @empty
                <tr><td colspan="6" style="text-align:center; padding:32px; color:#64748b;">No runs yet.</td></tr>
            @endforelse
            </tbody>
        </table>
        </div>
    </div>
</div>
@endsection
