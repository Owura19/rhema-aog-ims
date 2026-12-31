@extends('layouts.app')

@section('title', 'Funeral - levies to add')

@section('content')
<h2 style="font-size:20px; font-weight:700; color:#1e293b; margin-bottom:12px;">Funeral</h2>
@include('funeral._tabs', ['active' => $membership->member_id ? 'linked' : 'holding'])

<div class="card">
    <div class="card-header"><div class="card-title">Levies to add · funeral member no. {{ $membership->funeral_member_no }}</div></div>
    <div class="card-body">
        <div style="font-size:14px; color:#1e293b; margin-bottom:8px;">{{ $membership->full_name }}</div>
        @if($preview['to_add'] > 0)
            <p style="font-size:15px; font-weight:600; margin-bottom:8px;">This adds {{ $preview['to_add'] }} {{ $preview['to_add'] === 1 ? 'levy' : 'levies' }} totalling GH₵ {{ number_format($preview['cents'] / 100, 2) }}.</p>
            <p style="font-size:13px; color:#64748b; margin-bottom:12px;">These are levies from earlier funerals that this member now owes under their dues start month and withdrawal date, and that are not on record yet. Only missing levies are added; no existing levy on record is changed or removed.</p>
            <form method="POST" action="{{ route('funeral.levies.confirm', $membership) }}">
                @csrf
                <button type="submit" class="btn-primary">Add these levies</button>
                <a href="{{ route('funeral.show', $membership) }}" class="btn-outline" style="margin-left:8px;">Not now</a>
            </form>
        @else
            <p style="font-size:15px; font-weight:600; margin-bottom:8px;">Nothing to add. Every levy this member owes is already on record.</p>
            <a href="{{ route('funeral.show', $membership) }}" class="btn-outline">Back to the membership</a>
        @endif
        @if($preview['kept'] > 0)
            <p style="font-size:13px; color:#92400e; margin-top:14px;">{{ $preview['kept'] === 1 ? '1 levy already on record is kept and still counts.' : $preview['kept'].' levies already on record are kept and still count.' }}</p>
        @endif
    </div>
</div>
@endsection
