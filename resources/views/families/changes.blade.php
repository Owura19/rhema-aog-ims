@extends('layouts.app')

@section('title', 'Family change history')

@section('content')

<div style="margin-bottom:20px;">
    <a href="{{ route('families.index') }}" style="color:#64748b; font-size:13px; text-decoration:none;">
        <i class="fas fa-arrow-left"></i> Back to Families
    </a>
    <h2 style="font-size:20px; font-weight:700; color:#1e293b; margin-top:4px;">Family change history</h2>
    <div style="font-size:13px; color:#64748b;">Families created, renamed or deleted. A member's own family, role and relationship changes are on that member's change history.</div>
</div>

<div class="card">
    <div style="overflow-x:auto;">
        <table class="table">
            <thead>
                <tr><th>When</th><th>Who</th><th>What</th><th>Family</th><th>Old name</th><th>New name</th></tr>
            </thead>
            <tbody>
                @forelse($changes as $change)
                <tr>
                    <td style="white-space:nowrap; font-size:13px;">{{ $change->created_at?->format('M d, Y H:i') }}</td>
                    <td style="font-size:13px;">{{ $change->user_name ?? '—' }}</td>
                    <td style="font-weight:600;">{{ ucfirst($change->action) }}</td>
                    <td style="font-size:13px;">{{ $change->family_name }}</td>
                    <td style="font-size:13px;">{{ $change->old_value ?? '—' }}</td>
                    <td style="font-size:13px;">{{ $change->new_value ?? '—' }}</td>
                </tr>
                @empty
                <tr><td colspan="6" style="text-align:center; padding:40px; color:#94a3b8;">No family changes recorded yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if($changes->hasPages())
    <div style="padding:16px 24px; border-top:1px solid #f1f5f9;">{{ $changes->links() }}</div>
    @endif
</div>

@endsection
