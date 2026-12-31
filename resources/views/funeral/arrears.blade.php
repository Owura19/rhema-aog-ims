@extends('layouts.app')

@section('title', 'Funeral - arrears')

@section('content')
@php
    $money = fn ($v) => 'GH₵ '.number_format((float) $v, 2);
    $months = fn (int $n) => $n.' '.($n === 1 ? 'month' : 'months');
    $month = fn (?string $p) => $p ? \Carbon\Carbon::createFromFormat('!Y-m', $p)->format('M Y') : '—';
    $cut = $meta['cutover_label'];
    $status = $filters['status'];
    $titles = ['arrears' => 'Members in arrears', 'start_needed' => 'Start month needed', 'needs_review' => 'Needs review', 'levies_not_calculated' => 'Levies not calculated'];
    $notice = 'padding:10px 14px; border-radius:8px; font-size:13px; margin-bottom:12px;';
    $label = 'font-size:12px; color:#94a3b8; text-transform:uppercase; font-weight:600;';
    $tag = 'display:inline-block; margin-left:6px; padding:1px 8px; border-radius:999px; font-size:11px; font-weight:700;';
    $filtered = $filters['q'] !== '' || $filters['min_months'] > 0 || $filters['levies_only'] || $filters['never_levy'];
@endphp
<h2 style="font-size:20px; font-weight:700; color:#1e293b; margin-bottom:12px;">Funeral</h2>
@include('funeral._tabs', ['active' => 'arrears'])

@if(! $meta['has_records'])
    <div class="card"><div class="card-body" style="color:#475569;">No funeral records have been imported yet.</div></div>
@else
    <div style="font-size:12px; color:#94a3b8; margin-bottom:12px;">{{ $meta['caption'] }}, as of {{ \Carbon\Carbon::parse($meta['as_of'])->format('j M Y') }}</div>

    @if($meta['stale'])
        <div style="{{ $notice }} background:#fef3c7; color:#92400e;">These records stop on {{ \Carbon\Carbon::parse($meta['records_to'])->format('j M Y') }}, which is more than a month ago. Payments made since then are not counted, so arrears may be overstated.</div>
    @endif
    @if($attention['levies_not_calculated'] > 0)
        <div style="{{ $notice }} background:#fef3c7; color:#92400e;">{{ $attention['levies_not_calculated'] }} {!! $attention['levies_not_calculated'] === 1 ? 'member&#039;s' : 'members&#039;' !!} levies have not been calculated, so levy figures are incomplete.</div>
    @endif

    <div class="card" style="margin-bottom:16px;">
        <div class="card-body">
            <div style="display:grid; grid-template-columns:repeat(4,1fr); gap:14px; font-size:14px;">
                <div><div style="{{ $label }}">Members in arrears</div>{{ number_format($summary['in_arrears']) }} of {{ number_format($summary['members']) }} <span style="color:#94a3b8;">· {{ number_format($summary['good']) }} in good standing</span></div>
                <div><div style="{{ $label }}">Owed before {{ $cut }}</div>{{ $months($summary['before']['months']) }} · GH₵ {{ $summary['before']['amount_formatted'] }}</div>
                <div><div style="{{ $label }}">Owed from {{ $cut }}</div>{{ $months($summary['from']['months']) }} · GH₵ {{ $summary['from']['amount_formatted'] }}</div>
                <div><div style="{{ $label }}">Unpaid levies</div>{{ number_format($summary['levies']['count']) }} · GH₵ {{ $summary['levies']['amount_formatted'] }}</div>
            </div>
        </div>
    </div>

    <div style="font-size:13px; color:#475569; margin-bottom:12px;">
        <strong>Needs attention:</strong>
        @foreach(['start_needed' => 'Start month needed', 'needs_review' => 'Needs review', 'levies_not_calculated' => 'Levies not calculated'] as $key => $text)
            @if($attention[$key] > 0)
                <a href="{{ route('funeral.arrears', ['status' => $key]) }}" style="margin-left:10px; color:#2563eb; font-weight:600;">{{ $text }} ({{ $attention[$key] }})</a>
            @else
                <span style="margin-left:10px; color:#94a3b8;">{{ $text }} (0)</span>
            @endif
        @endforeach
        @if($status !== 'arrears')
            <a href="{{ route('funeral.arrears') }}" style="margin-left:14px; color:#2563eb;">&larr; Back to members in arrears</a>
        @endif
    </div>

    <div class="card">
        <div class="card-header">
            <div class="card-title">{{ $titles[$status] }} ({{ number_format($rows->total()) }})</div>
            <form method="GET" action="{{ route('funeral.arrears') }}" class="filter-bar" style="flex-wrap:wrap;">
                <input type="hidden" name="status" value="{{ $status }}">
                <input type="search" name="q" value="{{ $filters['q'] }}" placeholder="Name or funeral no." class="form-control" style="width:200px; max-width:100%;" aria-label="Find a member">
                <input type="number" name="min_months" min="1" value="{{ $filters['min_months'] ?: '' }}" placeholder="Months behind (min)" class="form-control" style="width:170px; max-width:100%;" aria-label="Minimum months behind">
                <label style="font-size:13px; display:flex; align-items:center; gap:4px;"><input type="checkbox" name="levies_only" value="1" {{ $filters['levies_only'] ? 'checked' : '' }}> Levies only</label>
                <label style="font-size:13px; display:flex; align-items:center; gap:4px;"><input type="checkbox" name="never_levy" value="1" {{ $filters['never_levy'] ? 'checked' : '' }}> Never paid a levy</label>
                <select name="sort" class="form-control" style="width:170px;" aria-label="Sort by">
                    @foreach(['total' => 'Most owed first', 'months' => 'Most months behind', 'oldest' => 'Oldest unpaid month', 'levies' => 'Most levies owed', 'name' => 'Name', 'no' => 'Funeral no.'] as $value => $text)
                        <option value="{{ $value }}" {{ $filters['sort'] === $value ? 'selected' : '' }}>{{ $text }}</option>
                    @endforeach
                </select>
                <button type="submit" class="btn-outline"><i class="fas fa-search"></i></button>
                @if($filtered || $filters['sort'] !== 'total')<a href="{{ route('funeral.arrears', $status === 'arrears' ? [] : ['status' => $status]) }}" class="btn-outline">Clear</a>@endif
            </form>
        </div>

        @if($status === 'start_needed')
            <div style="padding:12px 24px; font-size:13px; color:#64748b;">No dues start month is on record for these members, so dues cannot be worked out. Nothing is counted for them.</div>
        @elseif($status === 'needs_review')
            <div style="padding:12px 24px; font-size:13px; color:#64748b;">These members are marked not active but have no date of leaving. No dues are counted until a withdrawal date is set.</div>
        @elseif($status === 'levies_not_calculated')
            <div style="padding:12px 24px; font-size:13px; color:#64748b;">Levies have not been calculated for these members yet. Ask the administrator to run the levy backfill.</div>
        @endif

        <div style="overflow-x:auto;">
            <table class="table">
                <thead><tr><th>Funeral no.</th><th>Member</th><th>Months behind</th><th>Before {{ $cut }}</th><th>From {{ $cut }}</th><th>Unpaid levies</th><th>Total owed</th><th>Oldest unpaid</th><th></th></tr></thead>
                <tbody>
                    @forelse($rows as $r)
                    <tr>
                        <td>{{ $r['no'] }}</td>
                        <td style="font-weight:600;">
                            <a href="{{ route('funeral.show', $r['id']) }}" style="color:#1e293b; text-decoration:none;">{{ $r['name'] }}</a>
                            @if($r['not_linked'])<span style="{{ $tag }} background:#f1f5f9; color:#475569;">Not linked</span>@endif
                            @if($r['withdrawn'])<span style="{{ $tag }} background:#fef3c7; color:#92400e;">Withdrawn</span>@endif
                            @if($r['never_levy'])<span style="{{ $tag }} background:#fee2e2; color:#991b1b;">Never paid a levy</span>@endif
                        </td>
                        <td>{{ $r['months'] ?? '—' }}</td>
                        <td>{{ $r['before'] ? $money($r['before']['amount']) : '—' }}</td>
                        <td>{{ $r['from'] ? $money($r['from']['amount']) : '—' }}</td>
                        <td>
                            @if(! $r['levies_calculated'])<span style="{{ $tag }} margin-left:0; background:#fef3c7; color:#92400e;">Not calculated</span>
                            @elseif($r['levy_count'] > 0){{ $r['levy_count'] }} · {{ $money($r['levy_amount']) }}
                            @else — @endif
                        </td>
                        <td style="font-weight:600;">{{ $r['total_amount'] !== null ? $money($r['total_amount']) : '—' }}</td>
                        <td>{{ $month($r['oldest']) }}</td>
                        <td><a href="{{ route('funeral.show', $r['id']) }}" class="btn-outline btn-sm" title="Open"><i class="fas fa-eye"></i></a></td>
                    </tr>
                    @empty
                    <tr><td colspan="9" style="text-align:center; padding:40px; color:#94a3b8;">
                        @if($filtered)Nobody matches these filters.
                        @elseif($status === 'start_needed')No member needs a start month.
                        @elseif($status === 'needs_review')No member needs review.
                        @elseif($status === 'levies_not_calculated')Every member has their levies calculated.
                        @else Nobody is in arrears {{ $meta['caption'] }}.
                        @endif
                    </td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($rows->hasPages())<div style="padding:16px 24px; border-top:1px solid #f1f5f9;">{{ $rows->links() }}</div>@endif
    </div>
@endif
@endsection
