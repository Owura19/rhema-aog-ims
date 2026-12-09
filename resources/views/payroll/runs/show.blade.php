@extends('layouts.app')
@section('title', 'Payroll: ' . $run->monthLabel())

@section('content')
@include('payroll._tabs', ['active' => 'runs'])

@php
    $paid = $run->lines->whereNull('excluded_at');
    $left = $run->lines->whereNotNull('excluded_at');
@endphp

<div class="card" style="margin-bottom:20px;">
    <div class="card-header">
        <div class="card-title">
            Payroll for {{ $run->monthLabel() }}
            <span class="badge {{ $run->isFinalised() ? 'badge-success' : 'badge-warning' }}" style="margin-left:8px;">{{ ucfirst($run->status) }}</span>
        </div>
        <a href="{{ route('payroll.runs.index') }}" class="btn-outline btn-sm"><i class="fas fa-arrow-left"></i> All runs</a>
    </div>
    <div style="padding:12px 24px; font-size:13px; color:#64748b; border-bottom:1px solid #f1f5f9;">
        Prepared by {{ $run->creator?->name ?? '—' }} on {{ $run->created_at->format('j M Y H:i') }}.
        @if($run->isFinalised()) Finalised by {{ $run->finaliser?->name ?? '—' }} on {{ $run->finalised_at?->format('j M Y H:i') }}. @endif
        Nothing here is posted to the finance ledger or the Weekly Report.
    </div>

    @if($run->isDraft())
        <div style="padding:14px 24px; border-bottom:1px solid #f1f5f9; display:flex; flex-wrap:wrap; gap:10px; align-items:center;">
            <form method="POST" action="{{ route('payroll.runs.regenerate', $run) }}">@csrf
                <button class="btn-outline btn-sm" type="submit"><i class="fas fa-rotate"></i> Refresh from staff list</button>
            </form>
            <form method="POST" action="{{ route('payroll.runs.finalise', $run) }}" onsubmit="return confirm('Finalise and lock this payroll? Only a Super Admin can reopen it.');">@csrf
                <button class="btn-primary btn-sm" type="submit" @disabled(count($blockers) > 0)><i class="fas fa-lock"></i> Finalise and lock</button>
            </form>
        </div>
        @if($blockers)
            <div class="alert alert-warning" style="margin:14px 24px;">
                <strong>This run cannot be finalised yet:</strong>
                <ul style="margin:6px 0 0; padding-left:18px;">@foreach($blockers as $b)<li>{{ $b }}</li>@endforeach</ul>
            </div>
        @endif
    @else
        <div style="padding:14px 24px; border-bottom:1px solid #f1f5f9; display:flex; flex-wrap:wrap; gap:10px; align-items:center;">
            <span style="font-size:13px; color:#64748b;"><i class="fas fa-lock"></i> Locked: no edits.</span>
            <a href="{{ route('payroll.runs.payslips', $run) }}" class="btn-primary btn-sm"><i class="fas fa-file-pdf"></i> All payslips (PDF)</a>
            <a href="{{ route('payroll.runs.bank', $run) }}" class="btn-outline btn-sm"><i class="fas fa-file-excel"></i> Bank transfer schedule</a>
            <a href="{{ route('payroll.runs.paye', $run) }}" class="btn-outline btn-sm"><i class="fas fa-file-excel"></i> PAYE schedule (GRA)</a>
            <a href="{{ route('payroll.runs.ssnit', $run) }}" class="btn-outline btn-sm"><i class="fas fa-file-excel"></i> SSNIT schedule</a>
            @role('Super Admin')
                <form method="POST" action="{{ route('payroll.runs.reopen', $run) }}" style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;" onsubmit="return confirm('Reopen this finalised payroll as a draft?');">
                    @csrf
                    <input type="text" name="note" class="form-control" style="min-width:280px;" maxlength="500" placeholder="Why is it being reopened? (required)" required>
                    <button class="btn-danger btn-sm" type="submit"><i class="fas fa-lock-open"></i> Reopen</button>
                </form>
            @endrole
        </div>
    @endif

    @error('note') <div class="alert alert-danger" style="margin:14px 24px;">{{ $message }}</div> @enderror

    <div class="card-body" style="padding:0;">
        <div class="table-wrap">
        <table class="table">
            <thead>
                <tr><th>Name</th><th>Job title</th><th style="text-align:right;">Basic</th><th style="text-align:right;">SSNIT (employee)</th><th style="text-align:right;">Taxable</th><th style="text-align:right;">PAYE</th><th style="text-align:right;">Net pay</th><th style="text-align:right;">SSNIT employer (on top)</th><th></th></tr>
            </thead>
            <tbody>
            @forelse($paid as $line)
                <tr>
                    <td style="font-weight:600;">{{ $line->full_name }}</td>
                    <td>{{ $line->job_title }}</td>
                    <td style="text-align:right;">@cedis($line->basic)</td>
                    <td style="text-align:right;">@cedis($line->ssnit_employee)</td>
                    <td style="text-align:right;">@cedis($line->taxable)</td>
                    <td style="text-align:right;">@cedis($line->paye)</td>
                    <td style="text-align:right; font-weight:600;">@cedis($line->net)</td>
                    <td style="text-align:right;">@cedis($line->ssnit_employer)</td>
                    @if($run->isFinalised())
                        <td style="text-align:right;"><a href="{{ route('payroll.runs.payslip', [$run, $line]) }}" class="btn-outline btn-sm"><i class="fas fa-file-pdf"></i> Payslip</a></td>
                    @endif
                    @if($run->isDraft())
                        <td style="text-align:right;">
                            <details>
                                <summary class="btn-outline btn-sm" style="cursor:pointer; display:inline-block;">Leave out</summary>
                                <form method="POST" action="{{ route('payroll.runs.lines.exclude', [$run, $line]) }}" style="margin-top:6px; display:flex; gap:6px;">
                                    @csrf
                                    <input type="text" name="note" class="form-control" maxlength="500" placeholder="Reason (required)" required>
                                    <button class="btn-danger btn-sm" type="submit">Leave out</button>
                                </form>
                            </details>
                        </td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="9" style="text-align:center; padding:28px; color:#64748b;">Nobody is being paid in this run.</td></tr>
            @endforelse
            </tbody>
            @if($paid->isNotEmpty())
            <tfoot>
                <tr style="font-weight:700; background:#f8fafc;">
                    <td colspan="2">Total ({{ $paid->count() }} paid)</td>
                    <td style="text-align:right;">@cedis($run->total_basic)</td>
                    <td style="text-align:right;">@cedis($run->total_ssnit_employee)</td>
                    <td></td>
                    <td style="text-align:right;">@cedis($run->total_paye)</td>
                    <td style="text-align:right;">@cedis($run->total_net)</td>
                    <td style="text-align:right;">@cedis($run->total_ssnit_employer)</td>
                    <td></td>
                </tr>
            </tfoot>
            @endif
        </table>
        </div>
    </div>
</div>

@if($left->isNotEmpty())
<div class="card" style="margin-bottom:20px;">
    <div class="card-header"><div class="card-title">Left out of this month</div></div>
    <div class="card-body" style="padding:0;">
        <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Name</th><th>Reason</th><th>When</th>@if($run->isDraft())<th></th>@endif</tr></thead>
            <tbody>
            @foreach($left as $line)
                <tr style="color:#64748b;">
                    <td>{{ $line->full_name }}</td>
                    <td>{{ $line->excluded_note }}</td>
                    <td>{{ $line->excluded_at->format('j M Y H:i') }}</td>
                    @if($run->isDraft())
                    <td style="text-align:right;">
                        <form method="POST" action="{{ route('payroll.runs.lines.include', [$run, $line]) }}">@csrf
                            <button class="btn-accent btn-sm" type="submit">Include again</button>
                        </form>
                    </td>
                    @endif
                </tr>
            @endforeach
            </tbody>
        </table>
        </div>
    </div>
</div>
@endif

<div class="card">
    <div class="card-header"><div class="card-title">History</div></div>
    <div class="card-body" style="padding:0;">
        <div class="table-wrap">
        <table class="table">
            <thead><tr><th>When</th><th>Who</th><th>What</th><th>Note</th></tr></thead>
            <tbody>
            @foreach($run->events as $event)
                <tr>
                    <td style="white-space:nowrap;">{{ $event->created_at?->format('j M Y H:i') }}</td>
                    <td>{{ $event->user?->name ?? '—' }}</td>
                    <td>{{ ucfirst($event->action) }}@if($event->staff) : {{ $event->staff->full_name }}@endif</td>
                    <td>{{ $event->note }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        </div>
    </div>
</div>
@endsection
