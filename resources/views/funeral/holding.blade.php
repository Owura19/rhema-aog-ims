@extends('layouts.app')

@section('title', 'Funeral - not yet linked')

@section('content')
<h2 style="font-size:20px; font-weight:700; color:#1e293b; margin-bottom:12px;">Funeral</h2>
@include('funeral._tabs', ['active' => 'holding'])

<div class="card">
    <div class="card-header">
        <div class="card-title">Not yet linked ({{ $rows->total() }})</div>
        <form method="GET" action="{{ route('funeral.holding') }}" class="filter-bar">
            <input type="search" name="q" value="{{ $search }}" placeholder="Name, phone or funeral no." class="form-control" style="width:240px; max-width:100%;" aria-label="Find in the holding area">
            @include('funeral._standing_filter')
            <button type="submit" class="btn-outline"><i class="fas fa-search"></i></button>
        </form>
    </div>
    <div style="padding:12px 24px; font-size:13px; color:#64748b;">These people are on the funeral board's books but are not matched to a church member yet. Their payments are kept here until someone links them.</div>
    <div style="overflow-x:auto;">
        <table class="table">
            <thead><tr><th>Funeral no.</th><th>Name on funeral records</th><th>Phone</th><th>Dues payments</th><th>Levies</th><th>Standing</th><th></th></tr></thead>
            <tbody>
                @forelse($rows as $row)
                <tr>
                    <td>{{ $row->funeral_member_no }}</td>
                    <td style="font-weight:600;">{{ $row->full_name }}</td>
                    <td>{{ \App\Support\PhoneNumber::display(\App\Support\PhoneNumber::normalise($row->phone)) ?? ($row->phone ?: '—') }}</td>
                    <td>{{ $row->dues_payments_count }}</td>
                    <td>{{ $row->levy_payments_count }}</td>
                    @include('funeral._standing_cell', ['st' => $standings[$row->id] ?? null])
                    <td><a href="{{ route('funeral.show', $row) }}" class="btn-outline btn-sm" title="Open"><i class="fas fa-eye"></i></a></td>
                </tr>
                @empty
                <tr><td colspan="7" style="text-align:center; padding:40px; color:#94a3b8;">{{ ($search !== '' || $standingFilter !== '') ?'Nobody in the holding area matches that.' : 'Nobody is waiting to be linked.' }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if($rows->hasPages())<div style="padding:16px 24px; border-top:1px solid #f1f5f9;">{{ $rows->links() }}</div>@endif
    @include('funeral._standing_footer')
</div>
@endsection
