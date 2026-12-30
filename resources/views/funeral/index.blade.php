@extends('layouts.app')

@section('title', 'Funeral')

@section('content')
<h2 style="font-size:20px; font-weight:700; color:#1e293b; margin-bottom:12px;">Funeral</h2>
@include('funeral._tabs', ['active' => 'linked'])

<div class="card">
    <div class="card-header">
        <div class="card-title">Linked members ({{ $rows->total() }})</div>
        <form method="GET" action="{{ route('funeral.index') }}" class="filter-bar">
            <input type="search" name="q" value="{{ $search }}" placeholder="Name, member ID or funeral no." class="form-control" style="width:240px; max-width:100%;" aria-label="Find a linked member">
            <button type="submit" class="btn-outline"><i class="fas fa-search"></i></button>
        </form>
    </div>
    <div style="overflow-x:auto;">
        <table class="table">
            <thead><tr><th>Funeral no.</th><th>Member</th><th>Member ID</th><th>Status</th><th></th></tr></thead>
            <tbody>
                @forelse($rows as $row)
                <tr>
                    <td>{{ $row->funeral_member_no }}</td>
                    <td style="font-weight:600;"><a href="{{ route('members.show', $row->member_id) }}" style="color:#1e293b; text-decoration:none;">{{ trim($row->m_first.' '.$row->m_last) ?: '—' }}</a></td>
                    <td>{{ $row->m_code }}</td>
                    <td>{{ $row->is_active ? 'Active' : 'Not active' }}</td>
                    <td><a href="{{ route('funeral.show', $row) }}" class="btn-outline btn-sm" title="Open"><i class="fas fa-eye"></i></a></td>
                </tr>
                @empty
                <tr><td colspan="5" style="text-align:center; padding:40px; color:#94a3b8;">{{ $search !== '' ? 'No linked member matches that.' : 'No funeral memberships are linked yet.' }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if($rows->hasPages())<div style="padding:16px 24px; border-top:1px solid #f1f5f9;">{{ $rows->links() }}</div>@endif
</div>
@endsection
