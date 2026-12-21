@extends('layouts.app')

@section('title', 'Families')

@section('content')

<div style="margin-bottom:20px;">
    <a href="{{ route('members.index') }}" style="color:#64748b; font-size:13px; text-decoration:none;">
        <i class="fas fa-arrow-left"></i> Back to Members
    </a>
    <h2 style="font-size:20px; font-weight:700; color:#1e293b; margin-top:4px;">Families</h2>
    @role('Super Admin')
        <a href="{{ route('families.changes') }}" style="font-size:13px; color:#2563eb;">Change history</a>
    @endrole
    <div style="font-size:13px; color:#64748b;">A family is a household: who lives together and how they are related at home. Name it “Surname Family”, for example “Mensah Family”.</div>
</div>

@can('edit members')
<div class="card" style="margin-bottom:20px;">
    <div class="card-header"><div class="card-title"><i class="fas fa-plus" style="color:#16a34a; margin-right:8px;"></i>New family</div></div>
    <div class="card-body">
        <form method="POST" action="{{ route('families.store') }}" class="filter-bar">
            @csrf
            <input type="text" name="family_name" value="{{ old('family_name') }}" maxlength="255" required placeholder="e.g. Mensah Family"
                   class="form-control {{ $errors->has('family_name') ? 'is-invalid' : '' }}" style="width:320px; max-width:100%;" aria-label="Family name">
            @if(session('duplicate'))
                <label style="display:flex; gap:6px; align-items:center; font-size:14px;">
                    <input type="checkbox" name="confirm_duplicate" value="1" @checked(old('confirm_duplicate'))> Create it anyway
                </label>
            @endif
            <button type="submit" class="btn-primary"><i class="fas fa-plus"></i> Create family</button>
        </form>
        @error('family_name')<div class="invalid-feedback" style="font-size:13px;">{{ $message }}</div>@enderror
    </div>
</div>
@endcan

<div class="card">
    <div class="card-header">
        <div class="card-title"><i class="fas fa-people-roof" style="color:#7c3aed; margin-right:8px;"></i>All families ({{ $families->total() }})</div>
        <form method="GET" action="{{ route('families.index') }}" class="filter-bar">
            <input type="search" name="q" value="{{ $search }}" placeholder="Find a family" class="form-control" style="width:220px; max-width:100%;" aria-label="Find a family">
            <button type="submit" class="btn-outline"><i class="fas fa-search"></i></button>
        </form>
    </div>
    <div style="overflow-x:auto;">
        <table class="table">
            <thead><tr><th>Family</th><th>Members</th><th>Head</th><th></th></tr></thead>
            <tbody>
                @forelse($families as $family)
                <tr>
                    <td style="font-weight:600;"><a href="{{ route('families.show', $family) }}" style="color:#1e293b; text-decoration:none;">{{ $family->family_name }}</a></td>
                    <td>{{ $family->members_count }}</td>
                    <td>{{ $family->head?->full_name ?? '—' }}</td>
                    <td><a href="{{ route('families.household', $family) }}" class="btn-outline btn-sm" title="Household"><i class="fas fa-people-roof"></i></a> <a href="{{ route('families.show', $family) }}" class="btn-outline btn-sm" title="Manage"><i class="fas fa-eye"></i></a></td>
                </tr>
                @empty
                <tr><td colspan="4" style="text-align:center; padding:40px; color:#94a3b8;">
                    {{ $search !== '' ? 'No family matches that.' : 'No families yet.' }}
                </td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if($families->hasPages())
    <div style="padding:16px 24px; border-top:1px solid #f1f5f9;">{{ $families->links() }}</div>
    @endif
</div>

@endsection
