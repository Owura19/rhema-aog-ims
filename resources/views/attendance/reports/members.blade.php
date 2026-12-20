@extends('layouts.app')

@section('title', 'Member Attendance Record')

@section('content')

@php
    $cfg = config('attendance.member');
    $colors = ['Regular' => 'badge-success', 'Irregular' => 'badge-warning', 'New' => 'badge-info', 'Lapsed' => 'badge-danger', 'No record' => 'badge-gray'];
@endphp

<div style="margin-bottom:16px; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:10px;">
    <div>
        <h2 style="font-size:20px; font-weight:700; color:#1e293b;">Attendance Reports</h2>
        <div style="font-size:13px; color:#64748b;">Member attendance record · {{ $tracked }} tracked {{ \Illuminate\Support\Str::plural('Sunday', $tracked) }}</div>
    </div>
    <a href="{{ route('attendance.reports.members.export', array_filter(['status' => $status, 'q' => $q])) }}" class="btn-outline"><i class="fas fa-file-excel"></i> Download Excel</a>
</div>

@include('attendance.reports._tabs', ['active' => 'members'])

<div class="card" style="margin-bottom:16px; border-left:4px solid #ca8a04;">
    <div style="padding:14px 24px; font-size:13px; color:#475569; line-height:1.6;">
        <div>A <strong>tracked Sunday</strong> is a Sunday with at least one Present or Late record. A member attended it if they were on any service that day.
            <strong>Eligible Sundays</strong> are the tracked Sundays from the member's date joined (or first attendance, if earlier).
            Statuses are checked in this order:</div>
        <ul style="margin:6px 0 0 18px; padding:0;">
            <li><strong>New</strong>: first attendance, or date joined, within the last {{ $cfg['new_within'] }} tracked Sundays.</li>
            <li><strong>Lapsed</strong>: attended before, but not on any of the last {{ $cfg['lapsed_after'] }} tracked Sundays.</li>
            <li><strong>Regular</strong>: at least {{ $cfg['regular_percent'] }}% of eligible Sundays (and at least {{ $cfg['min_eligible'] }} eligible).</li>
            <li><strong>Irregular</strong>: attended at least once, but below that.</li>
            <li><strong>No record</strong>: never attended.</li>
        </ul>
        @if($tracked <= $cfg['new_within'])
            <div style="margin-top:6px; color:#b45309;"><strong>Only {{ $tracked }} tracked {{ \Illuminate\Support\Str::plural('Sunday', $tracked) }} so far:</strong>
                everyone who has attended counts as New until more than {{ $cfg['new_within'] }} Sundays are tracked.</div>
        @endif
        <div style="margin-top:6px;">Only Active members are listed. Visitors without a member record, and members without a fingerprint ID (unless marked by hand), have no record.</div>
    </div>
</div>

<div class="card" style="margin-bottom:16px;">
    <div style="padding:14px 24px; background:#f8fafc; border-radius:12px;">
        <form method="GET" action="{{ route('attendance.reports.members') }}" class="filter-bar">
            <input type="text" name="q" value="{{ $q }}" class="form-control" placeholder="Search name or member code" style="width:240px;">
            <select name="status" class="form-control" style="width:160px;">
                <option value="">All statuses</option>
                @foreach($statuses as $option)
                    <option value="{{ $option }}" {{ $status === $option ? 'selected' : '' }}>{{ $option }} ({{ $counts[$option] ?? 0 }})</option>
                @endforeach
            </select>
            <button type="submit" class="btn-primary"><i class="fas fa-search"></i> Filter</button>
            @if($status || $q)
                <a href="{{ route('attendance.reports.members') }}" class="btn-outline"><i class="fas fa-times"></i> Clear</a>
            @endif
        </form>
    </div>
</div>

<div class="card">
    <div style="overflow-x:auto;">
        @php($faces = \App\Models\Member::whereIn('id', array_column($rows, 'id'))->get(['id', 'first_name', 'photo', 'deleted_at'])->keyBy('id'))
        <table class="table">
            <thead>
                <tr>
                    <th>Member code</th>
                    <th>Name</th>
                    <th>Sundays attended</th>
                    <th>Eligible</th>
                    <th>Attendance</th>
                    <th>Status</th>
                    <th>Last attended</th>
                </tr>
            </thead>
            <tbody>
                @forelse($rows as $row)
                <tr>
                    <td style="font-family:monospace; font-size:12px;">{{ $row['member_id'] }}</td>
                    <td>
                        <div style="display:flex; align-items:center; gap:10px;">
                            @include('members._avatar', ['member' => $faces->get($row['id']), 'name' => $row['name']])
                            <a href="{{ route('members.show', $row['id']) }}" style="font-weight:600; color:#2563eb; text-decoration:none;">{{ $row['name'] }}</a>
                        </div>
                    </td>
                    <td style="font-weight:700;">{{ $row['attended'] }}</td>
                    <td style="color:#64748b;">{{ $row['eligible'] }}</td>
                    <td>{{ $row['percent'] === null ? '—' : $row['percent'] . '%' }}</td>
                    <td><span class="badge {{ $colors[$row['status']] ?? 'badge-gray' }}">{{ $row['status'] }}</span></td>
                    <td style="white-space:nowrap;">{{ $row['last'] ? \Carbon\Carbon::parse($row['last'])->format('M d, Y') : '—' }}</td>
                </tr>
                @empty
                <tr><td colspan="7" style="text-align:center; padding:40px; color:#94a3b8;">No members match.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

@endsection
