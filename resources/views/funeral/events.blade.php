@extends('layouts.app')

@section('title', 'Funeral - levies')

@section('content')
<h2 style="font-size:20px; font-weight:700; color:#1e293b; margin-bottom:12px;">Funeral</h2>
@include('funeral._tabs', ['active' => 'events'])

<div class="card">
    <div class="card-header"><div class="card-title">Funerals and levies ({{ $events->count() }})</div></div>
    <div style="padding:12px 24px; font-size:13px; color:#64748b;">The date of death was not kept in the funeral records, so the date the funeral was recorded is shown.</div>
    <div style="overflow-x:auto;">
        <table class="table">
            <thead><tr><th>Deceased</th><th>Recorded</th><th>Levy each</th><th>Levies paid</th><th>Collected</th><th>Notes</th></tr></thead>
            <tbody>
                @forelse($events as $event)
                <tr>
                    <td style="font-weight:600;">{{ $event->deceased_name }}</td>
                    <td>{{ $event->date_recorded?->format('j M Y') ?? '—' }}</td>
                    <td>GH₵ {{ number_format((float) $event->levy_amount, 2) }}</td>
                    <td>{{ $event->levy_payments_count }}</td>
                    <td>GH₵ {{ number_format((float) $event->levy_payments_sum_amount, 2) }}</td>
                    <td style="max-width:320px;">{{ $event->notes }}</td>
                </tr>
                @empty
                <tr><td colspan="6" style="text-align:center; padding:40px; color:#94a3b8;">No funerals imported yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div style="padding:12px 24px; font-size:12px; color:#94a3b8;">Levies paid and collected cover only the members imported so far.</div>
</div>
@endsection
