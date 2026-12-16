@extends('layouts.app')

@section('title', 'Attendance Logs')

@section('content')

<style>
    .att-statuses { display: flex; flex-wrap: wrap; gap: 6px 16px; align-items: center; flex-basis: 100%; margin: 0; padding: 0; border: 0; min-width: 0; }
    .att-statuses legend { float: left; margin-right: 16px; padding: 0; font-size: 13px; color: #64748b; }
    .att-statuses label { display: inline-flex; gap: 6px; align-items: center; font-size: 13px; color: #374151; cursor: pointer; }
    .att-phone-inline { display: none; }
    .att-phone-link { color: #2563eb; text-decoration: none; white-space: nowrap; }
    @media (max-width: 768px) {
        .att-phone-col { display: none; }
        .att-phone-inline { display: block; font-size: 12px; margin-top: 2px; }
    }
</style>

<div style="margin-bottom:24px; display:flex; align-items:center; justify-content:space-between;">
    <div>
        <h2 style="font-size:20px; font-weight:700; color:#1e293b;">Attendance Logs</h2>
        <div style="font-size:13px; color:#64748b;">All attendance records across all services</div>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <div class="card-title"><i class="fas fa-clipboard-list" style="color:#2563eb; margin-right:8px;"></i>All Records</div>
        @unless($list->error())
        {{-- The downloads carry the applied filters only: the ones this list was built from. --}}
        <div class="toolbar">
            <a href="{{ route('attendance.export.pdf', $list->filters()) }}" class="btn-outline btn-sm"><i class="fas fa-file-pdf"></i> Export PDF</a>
            <a href="{{ route('attendance.export.xlsx', $list->filters()) }}" class="btn-outline btn-sm"><i class="fas fa-file-excel"></i> Export Excel</a>
        </div>
        @endunless
    </div>
    @error('export')
    <div role="alert" style="margin:12px 24px 0; padding:10px 14px; background:#fef2f2; border:1px solid #fecaca; color:#b91c1c; border-radius:8px; font-size:13px;">{{ $message }}</div>
    @enderror

    <!-- Filters -->
    <div style="padding:16px 24px; border-bottom:1px solid #f1f5f9; background:#f8fafc;">
        <form method="GET" action="{{ route('attendance.index') }}" class="filter-bar" style="align-items:center;">
            <select name="service_id" class="form-control" style="width:220px;">
                <option value="">All Services</option>
                @foreach($services as $service)
                    <option value="{{ $service->id }}" {{ request('service_id') == $service->id ? 'selected' : '' }}>
                        {{ $service->name }} — {{ $service->service_date->format('M d, Y') }}
                    </option>
                @endforeach
            </select>
            <select name="member_id" class="form-control" style="width:200px;">
                <option value="">All Members</option>
                @foreach($members as $member)
                    <option value="{{ $member->id }}" {{ request('member_id') == $member->id ? 'selected' : '' }}>
                        {{ $member->full_name }}
                    </option>
                @endforeach
            </select>
            <fieldset class="att-statuses">
                <legend>Statuses (none ticked = all records)</legend>
                @foreach(\App\Services\Attendance\AttendanceLogList::statusOptions() as $value => $label)
                <label>
                    <input type="checkbox" name="status[]" value="{{ $value }}" @checked(in_array($value, $list->filters()['status'] ?? [], true))>
                    {{ $label }}
                </label>
                @endforeach
            </fieldset>
            <label style="display:flex; align-items:center; gap:6px; font-size:13px; color:#64748b;">
                From
                <input type="date" name="from" value="{{ $list->filters()['from'] ?? '' }}" class="form-control" style="width:160px;">
            </label>
            <label style="display:flex; align-items:center; gap:6px; font-size:13px; color:#64748b;">
                To
                <input type="date" name="to" value="{{ $list->filters()['to'] ?? '' }}" class="form-control" style="width:160px;">
            </label>
            <button type="submit" class="btn-primary"><i class="fas fa-search"></i> Filter</button>
            @if(request()->hasAny(['service_id','member_id','status','from','to']))
                <a href="{{ route('attendance.index') }}" class="btn-outline"><i class="fas fa-times"></i> Clear</a>
            @endif
        </form>
        <div style="font-size:12px; color:#94a3b8; margin-top:8px;">From and To are service dates. Put the same date in both for one day. "Did not attend" and "Missed after attending before" need one service or one date, and look at every service that day.</div>
        @if($list->error())
        <div role="alert" style="margin-top:10px; padding:10px 14px; background:#fef2f2; border:1px solid #fecaca; color:#b91c1c; border-radius:8px; font-size:13px;">{{ $list->error() }}</div>
        @endif
    </div>

    <!-- Table -->
    <div style="overflow-x:auto;">
        <table class="table">
            <thead>
                <tr>
                    <th>Member</th>
                    <th class="att-phone-col">Phone</th>
                    <th>Service</th>
                    <th>Status</th>
                    <th>Check-in Time</th>
                    <th>Method</th>
                    @can('manage attendance')<th>Action</th>@endcan
                </tr>
            </thead>
            <tbody>
                @forelse($logs as $log)
                <tr>
                    <td>
                        <div style="display:flex; align-items:center; gap:10px;">
                            <div class="member-avatar-placeholder">{{ strtoupper(substr($log->member->first_name,0,1)) }}</div>
                            <div>
                                <div style="font-weight:600;">{{ $log->member->full_name }}@if($log->member->trashed()) <span class="badge badge-gray">removed</span>@endif</div>
                                <div style="font-size:12px; color:#94a3b8;">{{ $log->member->member_id }}</div>
                                @if(filled($log->member->phone))
                                <div class="att-phone-inline"><a class="att-phone-link" href="tel:{{ preg_replace('/[^0-9+]/', '', $log->member->phone) }}">{{ $log->member->phone }}</a></div>
                                @endif
                            </div>
                        </div>
                    </td>
                    <td class="att-phone-col" style="font-size:13px;">
                        @if(filled($log->member->phone))
                            <a class="att-phone-link" href="tel:{{ preg_replace('/[^0-9+]/', '', $log->member->phone) }}">{{ $log->member->phone }}</a>
                        @else
                            —
                        @endif
                    </td>
                    <td>
                        <div style="font-weight:600; font-size:13px;">{{ $log->churchService->name }}</div>
                        <div style="font-size:12px; color:#94a3b8;">{{ $log->churchService->service_date->format('M d, Y') }}</div>
                    </td>
                    <td>
                        @if($log->status === 'Present')
                            <span class="badge badge-success">Present</span>
                        @elseif($log->status === 'Late')
                            <span class="badge badge-warning">Late</span>
                        @elseif($log->status === 'Absent')
                            <span class="badge badge-danger">Absent</span>
                        @elseif($log->status === 'Excused')
                            <span class="badge badge-info">Excused</span>
                        @else
                            {{-- No record: Did not attend, or Missed after attending before. --}}
                            <span class="badge badge-danger">{{ $log->status }}</span>
                        @endif
                    </td>
                    <td style="font-size:13px; color:#64748b;">
                        {{ $log->check_in_time ? $log->check_in_time->format('M d, Y g:i A') : '—' }}
                    </td>
                    <td>
                        @if(! $log->exists)
                            <span style="color:#64748b;">—</span>
                        @elseif($log->check_in_method === 'Biometric')
                            <span class="badge badge-info"><i class="fas fa-fingerprint"></i> Biometric</span>
                        @elseif($log->check_in_method === 'Auto')
                            <span class="badge badge-gray">Auto</span>
                        @else
                            <span class="badge badge-gray">Manual</span>
                        @endif
                    </td>
                    @can('manage attendance')
                    <td>
                        @if($log->exists)
                        <form method="POST" action="{{ route('attendance.destroy', $log) }}" onsubmit="return confirm('Remove this record?')">
                            @csrf @method('DELETE')
                            <button type="submit" class="btn-danger btn-sm"><i class="fas fa-trash"></i></button>
                        </form>
                        @endif
                    </td>
                    @endcan
                </tr>
                @empty
                <tr>
                    <td colspan="{{ auth()->user()->can('manage attendance') ? 7 : 6 }}" style="text-align:center; padding:60px; color:#94a3b8;">
                        <i class="fas fa-clipboard-list" style="font-size:48px; display:block; margin-bottom:16px;"></i>
                        <div style="font-size:16px; font-weight:600; margin-bottom:8px;">No attendance records found</div>
                        <div>Create a service and start marking attendance.</div>
                    </td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if($logs->hasPages())
    <div style="padding:16px 24px; border-top:1px solid #f1f5f9; display:flex; justify-content:space-between; align-items:center;">
        <div style="font-size:13px; color:#64748b;">
            Showing {{ $logs->firstItem() }} to {{ $logs->lastItem() }} of {{ $logs->total() }} records
        </div>
        {{ $logs->links() }}
    </div>
    @endif
</div>

@endsection