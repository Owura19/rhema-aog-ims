@extends('layouts.app')

@section('title', 'Funeral member no. '.$membership->funeral_member_no)

@section('content')
<h2 style="font-size:20px; font-weight:700; color:#1e293b; margin-bottom:12px;">Funeral</h2>
@include('funeral._tabs', ['active' => $membership->member_id ? 'linked' : 'holding'])

@error('note')<div class="alert alert-danger" style="margin-bottom:16px;">{{ $message }}</div>@enderror

<div class="card" style="margin-bottom:20px;">
    <div class="card-header"><div class="card-title">Funeral member no. {{ $membership->funeral_member_no }}</div></div>
    <div class="card-body">
        <div style="display:grid; grid-template-columns:repeat(3,1fr); gap:14px; font-size:14px;">
            <div><div style="font-size:12px; color:#94a3b8; text-transform:uppercase; font-weight:600;">Name on funeral records</div>{{ $membership->full_name }}</div>
            <div><div style="font-size:12px; color:#94a3b8; text-transform:uppercase; font-weight:600;">Phone</div>{{ \App\Support\PhoneNumber::display(\App\Support\PhoneNumber::normalise($membership->phone)) ?? ($membership->phone ?: '—') }}</div>
            <div><div style="font-size:12px; color:#94a3b8; text-transform:uppercase; font-weight:600;">Status</div>{{ $membership->is_active ? 'Active' : 'Not active' }}</div>
            <div><div style="font-size:12px; color:#94a3b8; text-transform:uppercase; font-weight:600;">Linked to</div>
                @if($membership->member)
                    <a href="{{ route('members.show', $membership->member) }}" style="color:#2563eb;">{{ $membership->member->full_name }} ({{ $membership->member->member_id }})</a>
                @else Not linked yet @endif
            </div>
            <div><div style="font-size:12px; color:#94a3b8; text-transform:uppercase; font-weight:600;">Dues start</div>{{ $membership->dues_start ?? '—' }}</div>
            <div><div style="font-size:12px; color:#94a3b8; text-transform:uppercase; font-weight:600;">Monthly dues</div>GH₵ {{ number_format((float) $membership->monthly_dues_amount, 2) }}</div>
        </div>
    </div>
</div>

@can('manage funeral')
    @if($membership->member_id)
    <div class="card" style="margin-bottom:20px;">
        <div class="card-header"><div class="card-title">Unlink</div></div>
        <div class="card-body">
            <form method="POST" action="{{ route('funeral.unlink', $membership) }}" class="filter-bar">
                @csrf
                <input type="text" name="note" required maxlength="500" placeholder="Why is it being unlinked?" class="form-control" style="width:340px; max-width:100%;" aria-label="Why is it being unlinked?">
                <button type="submit" class="btn-outline" onclick="return confirm('Unlink this funeral member from the church member?')">Unlink</button>
            </form>
        </div>
    </div>
    @else
    <div class="card" style="margin-bottom:20px;">
        <div class="card-header"><div class="card-title">Link to a church member</div></div>
        <div class="card-body">
            @if($suggestions->isNotEmpty())
                <div style="font-size:13px; color:#64748b; margin-bottom:8px;">Possible matches by name or phone. Check before linking.</div>
                @include('funeral._candidates', ['candidates' => $suggestions])
            @endif
            <form method="GET" action="{{ route('funeral.show', $membership) }}" class="filter-bar" style="margin-top:12px;">
                <input type="search" name="find" value="{{ $search }}" placeholder="Search members by name, ID or phone" class="form-control" style="width:300px; max-width:100%;" aria-label="Search members">
                <button type="submit" class="btn-outline"><i class="fas fa-search"></i></button>
            </form>
            @if($search !== '')
                @if($results->isEmpty())<div style="color:#94a3b8; margin-top:10px;">No member matches that.</div>
                @else @include('funeral._candidates', ['candidates' => $results]) @endif
            @endif
        </div>
    </div>
    @endif
    @include('funeral._manage_forms')
@endcan

@include('funeral._standing_panel', ['standing' => $standing])

<div class="card" style="margin-bottom:20px;">
    <div class="card-header"><div class="card-title">Dues and levies</div></div>
    <div class="card-body">
        <div style="font-size:12px; color:#94a3b8; margin-bottom:12px;">Per imported funeral board records{{ $recordsTo ? ', to '.\Carbon\Carbon::parse($recordsTo)->format('j M Y') : '' }}.</div>
        <div style="display:grid; grid-template-columns:repeat(3,1fr); gap:14px; font-size:14px;">
            <div><div style="font-size:12px; color:#94a3b8; text-transform:uppercase; font-weight:600;">Months paid</div>{{ $facts['months_paid'] }}</div>
            <div><div style="font-size:12px; color:#94a3b8; text-transform:uppercase; font-weight:600;">Total dues paid</div>GH₵ {{ number_format((float) $facts['total_paid'], 2) }}</div>
            <div><div style="font-size:12px; color:#94a3b8; text-transform:uppercase; font-weight:600;">Last payment</div>{{ $facts['last_payment_date'] ? \Carbon\Carbon::parse($facts['last_payment_date'])->format('j M Y') : '—' }}</div>
            <div><div style="font-size:12px; color:#94a3b8; text-transform:uppercase; font-weight:600;">First – last period</div>{{ $facts['first_period'] ?? '—' }}{{ $facts['last_period'] ? ' – '.$facts['last_period'] : '' }}</div>
            <div><div style="font-size:12px; color:#94a3b8; text-transform:uppercase; font-weight:600;">Months with no payment between</div>{{ $facts['gap_count'] }}</div>
            <div><div style="font-size:12px; color:#94a3b8; text-transform:uppercase; font-weight:600;">Levies paid</div>{{ $facts['levies_paid'] }} of {{ $facts['events_total'] }} · GH₵ {{ number_format((float) $facts['levies_total'], 2) }}</div>
        </div>
        @if($facts['grid'])
        <div style="overflow-x:auto; margin-top:12px;">
            <table style="border-collapse:collapse; font-size:12px;">
                <thead><tr><th style="padding:2px 8px; text-align:left; color:#94a3b8;">Year</th>@foreach(range(1, 12) as $mo)<th style="padding:2px 6px; color:#94a3b8;">{{ \Carbon\Carbon::create(2000, $mo, 1)->format('M') }}</th>@endforeach</tr></thead>
                <tbody>
                @foreach($facts['grid'] as $year => $months)
                    <tr><td style="padding:2px 8px; color:#475569;">{{ $year }}</td>@foreach(range(1, 12) as $mo)<td style="padding:2px 6px; text-align:center; color:{{ isset($months[$mo]) ? '#16a34a' : '#cbd5e1' }};">{{ isset($months[$mo]) ? '●' : '·' }}</td>@endforeach</tr>
                @endforeach
                </tbody>
            </table>
        </div>
        @endif
    </div>
    <div style="overflow-x:auto;">
        <table class="table">
            <thead><tr><th>Period</th><th>Amount</th><th>Paid on</th><th>Receipt</th><th>Status</th></tr></thead>
            <tbody>
                @forelse($dues as $d)
                <tr><td>{{ $d->period }}</td><td>GH₵ {{ number_format((float) $d->amount, 2) }}</td><td>{{ $d->payment_date->format('j M Y') }}</td><td>{{ $d->receipt_number ?? '—' }}</td><td>{{ $d->status }}</td></tr>
                @empty
                <tr><td colspan="5" style="text-align:center; padding:24px; color:#94a3b8;">No dues payments imported.</td></tr>
                @endforelse
            </tbody>
        </table>
        @if($facts['months_paid'] > $dues->count())<div style="padding:10px 24px; font-size:12px; color:#94a3b8;">Showing the latest {{ $dues->count() }} payments.</div>@endif
    </div>
</div>

<div class="card" style="margin-bottom:20px;">
    <div class="card-header"><div class="card-title">Levies</div></div>
    <div style="overflow-x:auto;">
        <table class="table">
            <thead><tr><th>Funeral</th><th>Recorded</th><th>Amount</th><th>Paid on</th></tr></thead>
            <tbody>
                @forelse($levies as $l)
                <tr><td>{{ $l->event?->deceased_name }}</td><td>{{ $l->event?->date_recorded?->format('j M Y') ?? '—' }}</td><td>GH₵ {{ number_format((float) $l->amount, 2) }}</td><td>{{ $l->payment_date->format('j M Y') }}</td></tr>
                @empty
                <tr><td colspan="4" style="text-align:center; padding:24px; color:#94a3b8;">No levies imported.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

<div class="card">
    <div class="card-header"><div class="card-title">History</div></div>
    <div style="overflow-x:auto;">
        <table class="table">
            <thead><tr><th>When</th><th>Who</th><th>What</th></tr></thead>
            <tbody>
                @forelse($changes as $c)
                <tr><td>{{ $c->created_at?->format('j M Y H:i') }}</td><td>{{ $c->user_name ?? 'System' }}</td><td>{{ $c->new_value }}@if($c->reason)<div style="font-size:12px; color:#64748b;">Reason: {{ $c->reason }}</div>@endif</td></tr>
                @empty
                <tr><td colspan="3" style="text-align:center; padding:24px; color:#94a3b8;">No history.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
