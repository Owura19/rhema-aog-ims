@extends('layouts.app')

@section('title', 'Absentee Follow-up')

@section('content')

<div style="margin-bottom:16px; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:10px;">
    <div>
        <h2 style="font-size:20px; font-weight:700; color:#1e293b;">Attendance Reports</h2>
        <div style="font-size:13px; color:#64748b;">Absentee follow-up</div>
    </div>
    @if($sunday)
        <a href="{{ route('attendance.reports.absentees.export') }}" class="btn-outline"><i class="fas fa-file-excel"></i> Download Excel</a>
    @endif
</div>

@include('attendance.reports._tabs', ['active' => 'absentees'])

<div class="card" style="margin-bottom:16px; border-left:4px solid #ca8a04;">
    <div style="padding:14px 24px; font-size:13px; color:#475569; line-height:1.6;">
        Active members who attended on an earlier Sunday but not on the latest Sunday with attendance recorded
        @if($sunday)(<strong>{{ \Carbon\Carbon::parse($sunday)->format('D, M d, Y') }}</strong>)@endif.
        A member counts as present on a Sunday if they attended any service that day.
        Members who have never been recorded, Inactive, Transferred, Deceased and Visitor members, and removed members are not listed.
        Members without a fingerprint ID appear only if they were marked by hand. This list contains phone numbers: please keep it private.
    </div>
</div>

@if($tracked < 2)
<div class="card">
    <div style="text-align:center; padding:60px; color:#94a3b8;">
        <i class="fas fa-phone" style="font-size:48px; display:block; margin-bottom:16px;"></i>
        <div style="font-size:16px; font-weight:600;">Not enough attendance yet</div>
        <div>At least two Sundays with recorded attendance are needed to say who has missed one.</div>
    </div>
</div>
@else
<div style="display:flex; gap:6px; margin-bottom:12px;">
    <a href="{{ route('attendance.reports.absentees') }}"
       style="padding:7px 14px; border-radius:8px; font-size:13px; font-weight:600; text-decoration:none; {{ $view === 'latest' ? 'background:#1e293b; color:#fff;' : 'background:#f1f5f9; color:#475569;' }}">
        Missed the latest Sunday ({{ count($all) }})
    </a>
    <a href="{{ route('attendance.reports.absentees', ['view' => 'streak']) }}"
       style="padding:7px 14px; border-radius:8px; font-size:13px; font-weight:600; text-decoration:none; {{ $view === 'streak' ? 'background:#1e293b; color:#fff;' : 'background:#f1f5f9; color:#475569;' }}">
        Missed {{ $needs }} or more in a row ({{ count($streak) }})
    </a>
</div>

<div class="card">
    <div style="overflow-x:auto;">
        {{-- These rows carry the member code, not the database id. --}}
        @php($faces = \App\Models\Member::whereIn('member_id', array_column($rows, 'member_id'))->get(['id', 'member_id', 'first_name', 'photo', 'deleted_at'])->keyBy('member_id'))
        <table class="table">
            <thead>
                <tr>
                    <th>Member code</th>
                    <th>Name</th>
                    <th>Phone</th>
                    <th>Alt phone</th>
                    <th>Cell groups</th>
                    <th>Last attended</th>
                    <th>Missed in a row</th>
                </tr>
            </thead>
            <tbody>
                @forelse($rows as $row)
                <tr>
                    <td style="font-family:monospace; font-size:12px;">{{ $row['member_id'] }}</td>
                    <td>
                        <div style="display:flex; align-items:center; gap:10px; font-weight:600;">
                            @include('members._avatar', ['member' => $faces->get($row['member_id']), 'name' => $row['name']])
                            {{ $row['name'] }}
                        </div>
                    </td>
                    <td>{{ $row['phone'] ?: '—' }}</td>
                    <td>{{ $row['alt_phone'] ?: '—' }}</td>
                    <td style="font-size:13px; color:#64748b;">{{ $row['cell_groups'] ?: '—' }}</td>
                    <td style="white-space:nowrap;">{{ \Carbon\Carbon::parse($row['last'])->format('M d, Y') }}</td>
                    <td><span class="badge {{ $row['missed'] >= $needs ? 'badge-danger' : 'badge-warning' }}">{{ $row['missed'] }}</span></td>
                </tr>
                @empty
                <tr><td colspan="7" style="text-align:center; padding:40px; color:#94a3b8;">Nobody to follow up.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endif

@endsection
