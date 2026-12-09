@extends('layouts.app')

@section('title', 'Weekly Attendance Summary')

@section('content')

<div style="margin-bottom:16px;">
    <h2 style="font-size:20px; font-weight:700; color:#1e293b;">Attendance Reports</h2>
    <div style="font-size:13px; color:#64748b;">Weekly summary by service</div>
</div>

@include('attendance.reports._tabs', ['active' => 'weekly'])

<div class="card" style="margin-bottom:16px;">
    <div style="padding:14px 24px; background:#f8fafc; border-radius:12px;">
        <form method="GET" action="{{ route('attendance.reports.weekly') }}" class="filter-bar">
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
        <div><strong>Please read:</strong> the First / Second split and the Late counts are approximate. People who arrive
            between 09:00 and 09:29 are marked <em>Late</em> on First Service, because Second Service has not started yet.
            <strong>The day's unique people is the reliable figure</strong>: a person on two services that day counts once.</div>
        <div style="margin-top:6px;">Visitors without a member record, and members without a fingerprint ID (unless marked by hand), do not appear here.
            On a Joint Service Sunday there is one service starting at 09:00, so Late is counted from 09:00.</div>
    </div>
</div>

@if(empty($sundays))
<div class="card">
    <div style="text-align:center; padding:60px; color:#94a3b8;">
        <i class="fas fa-calendar-week" style="font-size:48px; display:block; margin-bottom:16px;"></i>
        <div style="font-size:16px; font-weight:600;">No Sunday services yet</div>
    </div>
</div>
@else
<div class="card">
    <div style="overflow-x:auto;">
        <table class="table">
            <thead>
                <tr>
                    <th rowspan="2">Sunday</th>
                    @foreach($slots as $label)
                        <th colspan="3" style="text-align:center; border-left:1px solid #e2e8f0;">{{ $label }}</th>
                    @endforeach
                    <th rowspan="2" style="border-left:1px solid #e2e8f0;">Other services</th>
                    <th rowspan="2" style="border-left:1px solid #e2e8f0;">Unique people<br><span style="font-weight:400; font-size:11px;">(the day)</span></th>
                </tr>
                <tr>
                    @foreach($slots as $label)
                        <th style="border-left:1px solid #e2e8f0;">Present</th><th>On time</th><th>Late</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach($sundays as $sunday)
                <tr>
                    <td style="white-space:nowrap;">
                        <div style="font-weight:600;">{{ \Carbon\Carbon::parse($sunday['date'])->format('D, M d, Y') }}</div>
                        @if($sunday['joint'])<span class="badge badge-info">Joint Sunday</span>@endif
                    </td>
                    @if($sunday['no_data'])
                        <td colspan="{{ count($slots) * 3 + 2 }}" style="text-align:center; color:#94a3b8; font-style:italic;">
                            no data ({{ $sunday['services'] }} {{ \Illuminate\Support\Str::plural('service', $sunday['services']) }}, no attendance recorded yet)
                        </td>
                    @else
                        @foreach($slots as $key => $label)
                            @php $cell = $sunday['slots'][$key]; @endphp
                            @if($cell)
                                <td style="border-left:1px solid #f1f5f9; font-weight:700;">{{ $cell['present'] }}</td>
                                <td style="color:#16a34a;">{{ $cell['on_time'] }}</td>
                                <td style="color:#ca8a04;">{{ $cell['late'] }}</td>
                            @else
                                <td colspan="3" style="border-left:1px solid #f1f5f9; text-align:center; color:#cbd5e1;">—</td>
                            @endif
                        @endforeach
                        <td style="border-left:1px solid #f1f5f9; font-size:12px; color:#64748b;">
                            @forelse($sunday['other'] as $other)
                                <div>{{ $other['name'] }} {{ $other['start'] }}: <strong>{{ $other['present'] }}</strong> ({{ $other['on_time'] }} on time, {{ $other['late'] }} late)</div>
                            @empty
                                —
                            @endforelse
                        </td>
                        <td style="border-left:1px solid #f1f5f9; font-size:16px; font-weight:800; color:#1e293b;">{{ number_format($sunday['unique']) }}</td>
                    @endif
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
@endif

@endsection
