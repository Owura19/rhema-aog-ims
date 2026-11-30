@extends('layouts.app')

@section('title', 'SMS log')

@section('content')

<div class="card">
    <div class="card-header">
        <div class="card-title"><i class="fas fa-comment-sms" style="color:#2563eb; margin-right:8px;"></i>SMS log</div>
        <div style="font-size:12px; color:#94a3b8;">{{ number_format($logs->total()) }} {{ \Illuminate\Support\Str::plural('message', $logs->total()) }} &middot; kept for {{ \App\Models\SmsLog::KEEP_MONTHS }} months</div>
    </div>

    <form method="GET" action="{{ route('sms-log.index') }}" class="filter-bar" style="padding:12px 24px; border-bottom:1px solid #f1f5f9;">
        <select name="status" class="form-control" style="width:auto;" aria-label="Status">
            <option value="">All statuses</option>
            @foreach($statuses as $value)
                <option value="{{ $value }}" {{ $status === $value ? 'selected' : '' }}>{{ ucfirst($value) }}</option>
            @endforeach
        </select>
        <select name="type" class="form-control" style="width:auto;" aria-label="Type">
            <option value="">All types</option>
            @foreach($types as $value)
                <option value="{{ $value }}" {{ $type === $value ? 'selected' : '' }}>{{ ucfirst(str_replace('_', ' ', $value)) }}</option>
            @endforeach
        </select>
        <button type="submit" class="btn-outline btn-sm"><i class="fas fa-filter"></i> Filter</button>
    </form>

    <div class="table-wrap">
        <table class="table table-cards">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Type</th>
                    <th>Phone</th>
                    <th>Message</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                @forelse($logs as $log)
                <tr>
                    <td data-label="Date" style="font-size:13px; color:#64748b; white-space:nowrap;">{{ $log->created_at->format('j M Y, g:i A') }}</td>
                    <td data-label="Type" style="font-size:13px;">{{ ucfirst(str_replace('_', ' ', $log->type)) }}</td>
                    <td data-label="Phone" style="font-size:13px; white-space:nowrap;">{{ $log->masked_phone ?: '—' }}</td>
                    <td data-label="Message" style="max-width:420px; font-size:13px; color:#1e293b; overflow-wrap:anywhere;">
                        {{ $log->message }}
                        <div style="font-size:11px; color:#94a3b8;">{{ $log->segments }} SMS</div>
                    </td>
                    <td data-label="Status">
                        @php
                            $colour = ['queued' => '#2563eb', 'sent' => '#16a34a', 'failed' => '#dc2626', 'skipped' => '#64748b', 'unknown' => '#d97706'][$log->status] ?? '#64748b';
                        @endphp
                        <span style="font-weight:600; color:{{ $colour }};">{{ ucfirst($log->status) }}</span>
                        @if($log->skip_reason || $log->error)
                            <div style="font-size:11px; color:#94a3b8;">{{ $log->skip_reason ?: $log->error }}</div>
                        @endif
                    </td>
                </tr>
                @empty
                <tr>
                    <td colspan="5" class="empty-row" style="text-align:center; padding:40px; color:#94a3b8;">No messages.</td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if($logs->hasPages())
        <div style="padding:16px 24px;">{{ $logs->links() }}</div>
    @endif
</div>

@endsection
