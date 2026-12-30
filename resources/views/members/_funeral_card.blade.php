{{-- Funeral board records for this member. Facts only, from the imported records; no standing verdict. --}}
@if($funeral !== null && $funeral['memberships']->isNotEmpty())
<div class="card" style="margin-top:20px;">
    <div class="card-header">
        <div class="card-title"><i class="fas fa-dove" style="color:#475569; margin-right:8px;"></i>Funeral Board</div>
    </div>
    <div class="card-body">
        <div style="font-size:12px; color:#94a3b8; margin-bottom:12px;">
            Per imported funeral board records{{ $funeral['records_to'] ? ', to '.\Carbon\Carbon::parse($funeral['records_to'])->format('j M Y') : '' }}. Anything paid since then is not shown.
        </div>
        @foreach($funeral['memberships'] as $row)
            @php($f = $row['facts'])
            <div style="{{ ! $loop->first ? 'border-top:1px solid #e2e8f0; padding-top:14px; margin-top:14px;' : '' }}">
                <div style="font-weight:600; color:#1e293b; margin-bottom:8px;">
                    Funeral member no. {{ $row['membership']->funeral_member_no }}
                    <span style="font-weight:400; color:#64748b;">· {{ $row['membership']->is_active ? 'Active' : 'Not active' }}</span>
                </div>
                <div style="display:grid; grid-template-columns:repeat(3,1fr); gap:14px; font-size:14px;">
                    <div><div style="font-size:12px; color:#94a3b8; text-transform:uppercase; font-weight:600;">Months paid</div>{{ $f['months_paid'] }}</div>
                    <div><div style="font-size:12px; color:#94a3b8; text-transform:uppercase; font-weight:600;">Total dues paid</div>GH₵ {{ number_format((float) $f['total_paid'], 2) }}</div>
                    <div><div style="font-size:12px; color:#94a3b8; text-transform:uppercase; font-weight:600;">Last payment</div>{{ $f['last_payment_date'] ? \Carbon\Carbon::parse($f['last_payment_date'])->format('j M Y') : '—' }}</div>
                    <div><div style="font-size:12px; color:#94a3b8; text-transform:uppercase; font-weight:600;">First – last period</div>{{ $f['first_period'] ?? '—' }}{{ $f['last_period'] ? ' – '.$f['last_period'] : '' }}</div>
                    <div><div style="font-size:12px; color:#94a3b8; text-transform:uppercase; font-weight:600;">Months with no payment between</div>{{ $f['gap_count'] }}</div>
                    <div><div style="font-size:12px; color:#94a3b8; text-transform:uppercase; font-weight:600;">Levies paid</div>{{ $f['levies_paid'] }} of {{ $f['events_total'] }} events · GH₵ {{ number_format((float) $f['levies_total'], 2) }}</div>
                </div>
                @if($f['grid'])
                    <div style="overflow-x:auto; margin-top:12px;">
                        <table style="border-collapse:collapse; font-size:12px;">
                            <thead><tr><th style="padding:2px 8px; text-align:left; color:#94a3b8;">Year</th>@foreach(range(1, 12) as $mo)<th style="padding:2px 6px; color:#94a3b8;">{{ \Carbon\Carbon::create(2000, $mo, 1)->format('M') }}</th>@endforeach</tr></thead>
                            <tbody>
                            @foreach($f['grid'] as $year => $months)
                                <tr><td style="padding:2px 8px; color:#475569;">{{ $year }}</td>@foreach(range(1, 12) as $mo)<td style="padding:2px 6px; text-align:center; color:{{ isset($months[$mo]) ? '#16a34a' : '#cbd5e1' }};">{{ isset($months[$mo]) ? '●' : '·' }}</td>@endforeach</tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
                @if(\Illuminate\Support\Facades\Route::has('funeral.show'))
                    <a href="{{ route('funeral.show', $row['membership']) }}" style="font-size:13px; color:#2563eb; display:inline-block; margin-top:8px;">Open the funeral record</a>
                @endif
            </div>
        @endforeach
    </div>
</div>
@endif
