@extends('layouts.app')

@section('title', $family->family_name)

@section('content')

@php
    $titles = ['Head' => 'Head', 'Spouse' => 'Spouse', 'Child' => 'Children', 'Other' => 'Others'];
    $seePeople = auth()->user()->can('view members');
@endphp

<div style="margin-bottom:20px;">
    <a href="{{ route('families.index') }}" style="color:#64748b; font-size:13px; text-decoration:none;">
        <i class="fas fa-arrow-left"></i> Back to Families
    </a>
    <h2 style="font-size:20px; font-weight:700; color:#1e293b; margin-top:4px;">{{ $family->family_name }}</h2>
    <a href="{{ route('families.show', $family) }}" style="font-size:13px; color:#2563eb;">Manage this family</a>
</div>

@if(collect($groups)->flatten()->isEmpty())
    <div class="card"><div class="card-body" style="color:#94a3b8;">Nobody is in this family yet.</div></div>
@endif

@foreach($groups as $role => $people)
    @continue($people->isEmpty())
    <div class="card" style="margin-bottom:20px;">
        <div class="card-header"><div class="card-title">{{ $titles[$role] }} ({{ $people->count() }})</div></div>
        <div class="card-body">
            @foreach($people as $person)
                <div style="display:flex; align-items:center; gap:12px; padding:8px 0; border-bottom:1px solid #f1f5f9;">
                    @if(\App\Support\Families\Household::isUnder18($person))
                        {{-- Under 18: name only. No photo, no link to the record, nothing else. --}}
                        <strong>{{ $person->full_name }}</strong>
                    @else
                        @include('members._avatar', ['member' => $person])
                        @if($seePeople)
                            <a href="{{ route('members.show', $person) }}" style="font-weight:600; color:#1e293b; text-decoration:none;">{{ $person->full_name }}</a>
                        @else
                            <strong>{{ $person->full_name }}</strong>
                        @endif
                    @endif
                </div>
            @endforeach
        </div>
    </div>
@endforeach

@endsection
