@extends('layouts.app')

@section('title', $family->family_name)

@section('content')

<div style="margin-bottom:20px;">
    <a href="{{ route('families.index') }}" style="color:#64748b; font-size:13px; text-decoration:none;">
        <i class="fas fa-arrow-left"></i> Back to Families
    </a>
    <h2 style="font-size:20px; font-weight:700; color:#1e293b; margin-top:4px;">{{ $family->family_name }}</h2>
    <a href="{{ route('families.household', $family) }}" style="font-size:13px; color:#2563eb;">See the household</a>
</div>

<div class="card" style="margin-bottom:20px;">
    <div class="card-header"><div class="card-title"><i class="fas fa-people-roof" style="color:#7c3aed; margin-right:8px;"></i>Members ({{ $members->count() }})</div></div>
    <div class="card-body">
        @forelse($members as $member)
            <div style="padding:8px 0; border-bottom:1px solid #f1f5f9;">
                <strong>{{ $member->full_name }}</strong>
                <span style="color:#64748b; font-size:13px;">{{ $member->family_role ? '· ' . $member->family_role : '' }}</span>
            </div>
        @empty
            <div style="color:#94a3b8;">Nobody is in this family yet. Put a member here from their Edit or Complete profile screen.</div>
        @endforelse
    </div>
</div>

@can('edit members')
<div class="card" style="margin-bottom:20px;">
    <div class="card-header"><div class="card-title"><i class="fas fa-pen" style="color:#2563eb; margin-right:8px;"></i>Rename</div></div>
    <div class="card-body">
        <form method="POST" action="{{ route('families.update', $family) }}" class="filter-bar">
            @csrf
            @method('PUT')
            <input type="text" name="family_name" value="{{ old('family_name', $family->family_name) }}" maxlength="255" required
                   class="form-control {{ $errors->has('family_name') ? 'is-invalid' : '' }}" style="width:320px; max-width:100%;" aria-label="Family name">
            @if(session('duplicate'))
                <label style="display:flex; gap:6px; align-items:center; font-size:14px;">
                    <input type="checkbox" name="confirm_duplicate" value="1" @checked(old('confirm_duplicate'))> Rename it anyway
                </label>
            @endif
            <button type="submit" class="btn-primary"><i class="fas fa-save"></i> Rename</button>
        </form>
        @error('family_name')<div class="invalid-feedback" style="font-size:13px;">{{ $message }}</div>@enderror
    </div>
</div>
@endcan

@can('delete members')
<div class="card">
    <div class="card-header"><div class="card-title"><i class="fas fa-trash" style="color:#dc2626; margin-right:8px;"></i>Delete</div></div>
    <div class="card-body">
        @if($members->isEmpty())
            <form method="POST" action="{{ route('families.destroy', $family) }}" onsubmit="return confirm('Delete the family {{ addslashes($family->family_name) }}?')">
                @csrf
                @method('DELETE')
                <button type="submit" class="btn-danger"><i class="fas fa-trash"></i> Delete this family</button>
            </form>
        @else
            <div style="font-size:13px; color:#64748b;">A family can only be deleted when nobody is in it. Move its {{ $members->count() }} {{ $members->count() === 1 ? 'member' : 'members' }} out first.</div>
        @endif
    </div>
</div>
@endcan

@endsection
