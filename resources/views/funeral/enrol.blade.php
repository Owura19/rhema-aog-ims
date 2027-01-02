@extends('layouts.app')

@section('title', 'Enrol in the funeral list')

@php
    $notice = 'padding:10px 14px; border-radius:8px; font-size:13px; margin-bottom:12px;';
    $label = 'font-size:12px; color:#64748b; font-weight:600; display:block; margin-bottom:3px;';
@endphp

@section('content')
<h2 style="font-size:20px; font-weight:700; color:#1e293b; margin-bottom:12px;">Enrol in the funeral list</h2>

<div class="card" style="max-width:640px;">
    <div class="card-header"><div class="card-title">{{ $member['name'] }}</div><span style="font-size:12px; color:#64748b;">{{ $member['status'] }}</span></div>
    <div class="card-body">
        <div style="font-size:13px; color:#475569; margin-bottom:12px;">This church member has no funeral record. Enrolling gives them the next funeral number
            (currently <strong>{{ $nextNumber }}</strong>; the number is fixed when you confirm) and starts their dues from the month below.</div>

        @if($duplicates !== [])
            <div style="{{ $notice }} background:#fef3c7; color:#92400e;">
                <div style="font-weight:700; margin-bottom:4px;">There may already be a funeral record for this person.</div>
                @if($canOpenFuneralPage)
                    <div>Funeral records with the same name that are not linked to a church member:</div>
                    <ul style="margin:4px 0 6px 18px;">
                        @foreach($duplicates as $d)
                            <li>No. {{ $d['no'] }} · <a href="{{ route('funeral.show', $d['id']) }}" style="font-weight:700;">{{ $d['name'] }}</a></li>
                        @endforeach
                    </ul>
                    <div>If one of these is the same person, open it and link it there instead of enrolling a second record.</div>
                @else
                    <div>Check the funeral list before enrolling a second record.</div>
                @endif
            </div>
        @endif

        <form method="POST" action="{{ route('funeral.enrol.store') }}">
            @csrf
            <input type="hidden" name="person" value="{{ $member['id'] }}">
            <div style="margin-bottom:12px;">
                <label for="enrol-start" style="{{ $label }}">Dues start month</label>
                <input type="month" id="enrol-start" name="start" value="{{ $start }}" min="{{ $min }}" max="{{ $max }}" class="form-control" style="width:180px;">
                <div style="font-size:12px; color:#64748b; margin-top:4px;">Normally this month. A month before this one may add levies from earlier funerals; you will be asked to check them next.</div>
            </div>

            @if($duplicates !== [])
                <div style="margin-bottom:12px;">
                    <label style="font-size:13px; display:flex; gap:8px; align-items:center;"><input type="checkbox" name="different" value="1"> I have checked: this is a different person</label>
                </div>
            @endif

            <button type="submit" class="btn-primary">Enrol</button>
            <a href="{{ route('funeral.record', ['person' => $member['id']]) }}" class="btn-outline" style="margin-left:8px;">Cancel</a>
        </form>
    </div>
</div>
@endsection
