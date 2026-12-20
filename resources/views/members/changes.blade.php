@extends('layouts.app')

@section('title', 'Change history — ' . $member->full_name)

@section('content')

<div style="margin-bottom:20px;">
    <a href="{{ route('members.show', $member) }}" style="color:#64748b; font-size:13px; text-decoration:none;">
        <i class="fas fa-arrow-left"></i> Back to {{ $member->full_name }}
    </a>
    <h2 style="font-size:20px; font-weight:700; color:#1e293b; margin-top:4px;">Change history</h2>
</div>

<div class="card">
    <div style="overflow-x:auto;">
        <table class="table">
            <thead>
                <tr><th>When</th><th>Who</th><th>Field</th><th>Old value</th><th>New value</th></tr>
            </thead>
            <tbody>
                @forelse($changes as $change)
                <tr>
                    <td style="white-space:nowrap; font-size:13px;">{{ $change->created_at?->format('M d, Y H:i') }}</td>
                    <td style="font-size:13px;">{{ $change->user_name ?? '—' }}</td>
                    <td style="font-weight:600;">{{ \App\Support\Members\MemberAudit::FIELDS[$change->field] ?? $change->field }}</td>
                    <td style="font-size:13px; white-space:pre-line; word-break:break-word;">{{ $change->old_value ?? '—' }}</td>
                    <td style="font-size:13px; white-space:pre-line; word-break:break-word;">{{ $change->new_value ?? '—' }}</td>
                </tr>
                @empty
                <tr><td colspan="5" style="text-align:center; padding:40px; color:#94a3b8;">No changes recorded yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if($changes->hasPages())
    <div style="padding:16px 24px; border-top:1px solid #f1f5f9;">{{ $changes->links() }}</div>
    @endif
</div>

@endsection
