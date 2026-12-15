@extends('layouts.app')

@section('title', $harvest->name)

@section('content')

<div style="margin-bottom:16px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
    <a href="{{ route('harvests.index') }}" style="color:#64748b; text-decoration:none; font-size:14px;"><i class="fas fa-arrow-left"></i> Back to Harvest Campaigns</a>
    @can('edit finance')
    <div class="toolbar">
        <a href="{{ route('harvests.link-payments', ['harvest' => $harvest->id]) }}" class="btn-outline btn-sm"><i class="fas fa-link"></i> Link payments</a>
        <a href="{{ route('harvests.edit', $harvest) }}" class="btn-outline btn-sm"><i class="fas fa-pen"></i> Edit Campaign</a>
    </div>
    @endcan
</div>

@php $totals = $list->campaignTotals(); @endphp
<!-- Top stats -->
<div class="stat-grid" style="margin-bottom:20px;">
    <div class="stat-card">
        <div class="stat-icon" style="background:#f3e8ff;">
            <i class="fas fa-bullseye" style="color:#7c3aed;"></i>
        </div>
        <div>
            <div class="stat-value stat-money">@cedis($totals['target'])</div>
            <div class="stat-label">Target</div>
        </div>
    </div>
    <div class="stat-card">
        <div class="stat-icon" style="background:#dbeafe;">
            <i class="fas fa-hand-holding-heart" style="color:#2563eb;"></i>
        </div>
        <div>
            <div class="stat-value stat-money">@cedis($totals['pledged'])</div>
            <div class="stat-label">Total Pledged</div>
        </div>
    </div>
    <div class="stat-card">
        <div class="stat-icon" style="background:#dcfce7;">
            <i class="fas fa-check-circle" style="color:#16a34a;"></i>
        </div>
        <div>
            <div class="stat-value stat-money">@cedis($totals['collected'])</div>
            <div class="stat-label">Collected</div>
        </div>
    </div>
    <div class="stat-card">
        <div class="stat-icon" style="background:#fef9c3;">
            <i class="fas fa-hourglass-half" style="color:#ca8a04;"></i>
        </div>
        <div>
            <div class="stat-value stat-money">@cedis($totals['outstanding'])</div>
            <div class="stat-label">Outstanding</div>
        </div>
    </div>
</div>

<!-- Progress card -->
<div class="card" style="margin-bottom:20px;">
    <div class="card-header">
        <div class="card-title"><i class="fas fa-wheat-awn" style="color:#ca8a04; margin-right:8px;"></i>{{ $harvest->name }}</div>
        <div style="font-size:13px; color:#64748b;">
            @if($harvest->harvest_date)
                @php $days = $harvest->days_to_harvest; @endphp
                @if($days > 0)
                    <i class="fas fa-calendar"></i> {{ $days }} days to harvest ({{ $harvest->harvest_date->format('M d, Y') }})
                @elseif($days === 0)
                    <i class="fas fa-calendar-check"></i> Harvest is today!
                @else
                    <i class="fas fa-calendar-check"></i> Harvest was {{ $harvest->harvest_date->format('M d, Y') }}
                @endif
            @endif
        </div>
    </div>
    <div class="card-body">
        <!-- Collected vs target -->
        <div style="margin-bottom:6px; display:flex; justify-content:space-between; font-size:13px;">
            <span style="color:#64748b;">Collected toward target</span>
            <span style="font-weight:700;">{{ $harvest->target_progress }}%</span>
        </div>
        <div style="background:#f1f5f9; border-radius:20px; height:14px; overflow:hidden; margin-bottom:18px; position:relative;">
            <div style="background:#16a34a; height:14px; width:{{ $harvest->target_progress }}%;"></div>
        </div>

        <!-- Pledged vs target -->
        <div style="margin-bottom:6px; display:flex; justify-content:space-between; font-size:13px;">
            <span style="color:#64748b;">Pledged toward target</span>
            <span style="font-weight:700;">{{ $harvest->pledged_progress }}%</span>
        </div>
        <div style="background:#f1f5f9; border-radius:20px; height:14px; overflow:hidden;">
            <div style="background:#2563eb; height:14px; width:{{ $harvest->pledged_progress }}%;"></div>
        </div>

        @if($harvest->description)
        <div style="margin-top:16px; color:#64748b; font-size:14px;">{{ $harvest->description }}</div>
        @endif
    </div>
</div>

<!-- Pledgers list -->
<div class="card">
    <div class="card-header">
        <div class="card-title"><i class="fas fa-users" style="color:#2563eb; margin-right:8px;"></i>Harvest Pledgers ({{ $list->everyone()->count() }})</div>
        <div class="toolbar">
            <a href="{{ route('harvests.export.pdf', $harvest) }}" class="btn-outline btn-sm" data-export><i class="fas fa-file-pdf"></i> Export PDF</a>
            <a href="{{ route('harvests.export.xlsx', $harvest) }}" class="btn-outline btn-sm" data-export><i class="fas fa-file-excel"></i> Export Excel</a>
        </div>
        @can('manage pledges')
        <a href="{{ route('pledges.create') }}" class="btn-primary btn-sm"><i class="fas fa-plus"></i> Add Pledge</a>
        @endcan
    </div>
    @error('pdf')
    <div style="margin-bottom:14px; padding:10px 14px; background:#fef2f2; border:1px solid #fecaca; color:#b91c1c; border-radius:8px; font-size:13px;">{{ $message }}</div>
    @enderror
    <div style="margin-bottom:14px;">
        <input type="text" id="pledgeSearchBox" onkeyup="filterHarvestPledges()" class="form-control" placeholder="Search by name or reference..." style="max-width:320px;">
    </div>
    <div style="overflow-x:auto;">
        <table class="table" id="harvestPledgesTable">
            <thead>
                <tr>
                    <th>Pledger</th>
                    <th style="text-align:right;">Pledged</th>
                    <th style="text-align:right;">Paid</th>
                    <th style="text-align:right;">Balance</th>
                    <th style="width:120px;">Progress</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody id="harvestPledgesBody">
                @forelse($list->rows() as $row)
                @php $pledge = $row['pledge']; @endphp
                <tr class="pledge-row" data-search="{{ strtolower($row['name'] . ' ' . $row['reference']) }}">
                    <td>
                        @can('view pledges')
                        <a href="{{ route('pledges.show', $pledge) }}" style="font-weight:600; color:#2563eb; text-decoration:none;">{{ $row['name'] }}</a>
                        @else
                        <span style="font-weight:600; color:#374151;">{{ $row['name'] }}</span>
                        @endcan
                        <div style="font-size:11px; color:#94a3b8;">{{ $row['reference'] }}</div>
                    </td>
                    <td style="text-align:right;">{{ number_format($row['pledged'], 2) }}</td>
                    <td style="text-align:right; color:#16a34a;">{{ number_format($row['paid'], 2) }}</td>
                    <td style="text-align:right; color:{{ $row['balance'] > 0 ? '#dc2626' : '#64748b' }};">{{ number_format($row['balance'], 2) }}</td>
                    <td>
                        <div style="background:#f1f5f9; border-radius:20px; height:8px; overflow:hidden;">
                            <div style="background:#16a34a; height:8px; width:{{ $row['percent'] }}%;"></div>
                        </div>
                        <div style="font-size:11px; color:#94a3b8; margin-top:2px;">{{ $row['percent'] }}%</div>
                    </td>
                    <td>
                        @if($row['status'] === 'Fulfilled')
                            <span class="badge badge-success">Fulfilled</span>
                        @else
                            <span class="badge badge-info">Active</span>
                        @endif
                    </td>
                </tr>
                @empty
                <tr>
                    <td colspan="6" style="text-align:center; color:#94a3b8; padding:30px;">
                        No pledges tied to this harvest yet. Create a pledge and select this campaign.
                    </td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

<script>
function filterHarvestPledges() {
    const term = document.getElementById('pledgeSearchBox').value.toLowerCase();
    // The exports follow the search: carry the typed words in the download links.
    document.querySelectorAll('a[data-export]').forEach(function (a) {
        const url = new URL(a.href, window.location.origin);
        if (term.trim() === '') { url.searchParams.delete('q'); } else { url.searchParams.set('q', term.trim().slice(0, 100)); }
        a.href = url.toString();
    });
    document.querySelectorAll('#harvestPledgesBody .pledge-row').forEach(function (row) {
        row.style.display = row.getAttribute('data-search').includes(term) ? '' : 'none';
    });
}
</script>

@endsection