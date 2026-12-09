@extends('layouts.app')

@section('title', 'Attendance Trend')

@section('content')

<div style="margin-bottom:16px;">
    <h2 style="font-size:20px; font-weight:700; color:#1e293b;">Attendance Reports</h2>
    <div style="font-size:13px; color:#64748b;">Trend across Sundays</div>
</div>

@include('attendance.reports._tabs', ['active' => 'trend'])

<div class="card" style="margin-bottom:16px;">
    <div style="padding:14px 24px; background:#f8fafc; border-radius:12px;">
        <form method="GET" action="{{ route('attendance.reports.trend') }}" class="filter-bar">
            <label for="weeks" style="font-size:13px; font-weight:600; color:#475569;">Show the last</label>
            <select name="weeks" id="weeks" class="form-control" style="width:110px;" onchange="this.form.submit()">
                @foreach($choices as $choice)
                    <option value="{{ $choice }}" {{ $weeks === $choice ? 'selected' : '' }}>{{ $choice }} Sundays</option>
                @endforeach
            </select>
            <noscript><button class="btn-outline" type="submit">Show</button></noscript>
        </form>
    </div>
</div>

<div class="card" style="margin-bottom:16px; border-left:4px solid #ca8a04;">
    <div style="padding:14px 24px; font-size:13px; color:#475569; line-height:1.6;">
        Each Sunday is the number of <strong>unique people</strong> who attended any service that day, so Sundays with one Joint Service
        and Sundays with two services can be compared. The change is against the Sunday before it; it is blank when either Sunday has no data.
        Late counts are not compared here: Late is counted from each service's own start time, which differs on a Joint Sunday.
        Visitors without a member record, and members without a fingerprint ID, do not appear.
    </div>
</div>

@if(empty($rows))
<div class="card">
    <div style="text-align:center; padding:60px; color:#94a3b8;">
        <i class="fas fa-chart-line" style="font-size:48px; display:block; margin-bottom:16px;"></i>
        <div style="font-size:16px; font-weight:600;">No Sunday services yet</div>
    </div>
</div>
@else
@php $max = max(1, collect($rows)->max('unique')); @endphp
<div class="card">
    <div style="overflow-x:auto;">
        <table class="table">
            <thead>
                <tr>
                    <th>Sunday</th>
                    <th style="min-width:260px;">Unique people</th>
                    <th>Change</th>
                    <th>Change %</th>
                </tr>
            </thead>
            <tbody>
                @foreach(array_reverse($rows) as $row)
                <tr>
                    <td style="white-space:nowrap;">
                        <div style="font-weight:600;">{{ \Carbon\Carbon::parse($row['date'])->format('D, M d, Y') }}</div>
                        @if($row['joint'])<span class="badge badge-info">Joint Sunday (1 service)</span>@endif
                    </td>
                    @if($row['no_data'])
                        <td colspan="3" style="color:#94a3b8; font-style:italic;">no data</td>
                    @else
                        <td>
                            <div style="display:flex; align-items:center; gap:10px;">
                                <div style="flex:1; background:#f1f5f9; border-radius:20px; height:8px; overflow:hidden;">
                                    <div style="width:{{ round($row['unique'] / $max * 100) }}%; height:100%; background:#2563eb; border-radius:20px;"></div>
                                </div>
                                <span style="font-size:16px; font-weight:800; color:#1e293b; min-width:44px; text-align:right;">{{ number_format($row['unique']) }}</span>
                            </div>
                        </td>
                        @if($row['change'] === null)
                            <td style="color:#cbd5e1;">—</td><td style="color:#cbd5e1;">—</td>
                        @else
                            @php $color = $row['change'] > 0 ? '#16a34a' : ($row['change'] < 0 ? '#dc2626' : '#64748b'); @endphp
                            <td style="font-weight:700; color:{{ $color }};">{{ $row['change'] > 0 ? '+' : '' }}{{ $row['change'] }}</td>
                            <td style="color:{{ $color }};">
                                @if($row['change_percent'] === null) — @else {{ $row['change_percent'] > 0 ? '+' : '' }}{{ $row['change_percent'] }}% @endif
                            </td>
                        @endif
                    @endif
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
@endif

@endsection
