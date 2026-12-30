{{-- Funeral Board summary on the Finance Report. Read-only; not part of the Finance totals. Shown only when $funeral is set. --}}
@if(! empty($funeral))
<div class="card" style="margin-bottom:20px;">
    <div class="card-header">
        <div class="card-title"><i class="fas fa-dove" style="color:#475569; margin-right:8px;"></i>Funeral Board</div>
    </div>
    <div class="card-body">
        <div style="font-size:12px; color:#64748b; margin-bottom:12px;">
            Funeral Board: per imported records, to {{ \Carbon\Carbon::parse($funeral['records_to'])->format('j M Y') }}. Not part of the Finance totals.
            Many months were entered in bulk, so the dates here are entry dates, not the months the payments were for.
        </div>
        <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(190px,1fr)); gap:14px; font-size:14px;">
            <div><div style="font-size:12px; color:#94a3b8; text-transform:uppercase; font-weight:600;">Dues collected</div>
                GH₵ {{ number_format((float) $funeral['dues_total'], 2) }} <span style="color:#64748b;">({{ number_format($funeral['dues_count']) }} payments)</span></div>
            <div><div style="font-size:12px; color:#94a3b8; text-transform:uppercase; font-weight:600;">Levies collected</div>
                GH₵ {{ number_format((float) $funeral['levy_total'], 2) }} <span style="color:#64748b;">({{ number_format($funeral['levy_count']) }} payments)</span></div>
            <div><div style="font-size:12px; color:#94a3b8; text-transform:uppercase; font-weight:600;">Members who paid</div>{{ number_format($funeral['members_paid']) }}</div>
        </div>
        @if($funeral['per_year'])
        <div style="overflow-x:auto; margin-top:14px;">
            <table class="table" style="max-width:420px;">
                <thead><tr><th>Year entered</th><th>Dues payments</th><th>Dues collected</th></tr></thead>
                <tbody>
                @foreach($funeral['per_year'] as $row)
                    <tr><td>{{ $row['year'] }}</td><td>{{ number_format($row['count']) }}</td><td>GH₵ {{ number_format((float) $row['total'], 2) }}</td></tr>
                @endforeach
                </tbody>
            </table>
        </div>
        @endif
    </div>
</div>
@endif
