@extends('layouts.app')

@section('title', 'Complete profile')

@section('content')

@php
    $gaps = ['other_name'];   // many people have none: not worth asking for
    $field = function (string $name, string $label, string $type = 'text', ?array $options = null, string $extra = '') use ($values, $errors, $gaps) {
        $missing = $values[$name] === '' && ! in_array($name, $gaps, true);
        $value = (string) old($name, $values[$name]);
        $class = 'form-control' . ($errors->has($name) ? ' is-invalid' : '') . ($missing ? ' is-missing' : '');
        $html = '<div class="cp-field"><label class="form-label" for="cp-' . $name . '">' . e($label)
            . ($missing ? ' <span class="cp-missing">Missing</span>' : '') . '</label>';
        if ($options === null) {
            $html .= '<input type="' . $type . '" id="cp-' . $name . '" name="' . $name . '" value="' . e($value) . '" class="' . $class . '" ' . $extra . '>';
        } else {
            $html .= '<select id="cp-' . $name . '" name="' . $name . '" class="' . $class . '">';
            $html .= '<option value="">' . ($values[$name] === '' ? 'Choose…' : 'Leave as it is') . '</option>';
            // A value from an older import that isn't offered stays visible.
            if ($values[$name] !== '' && ! array_key_exists($values[$name], $options)) {
                $options = [$values[$name] => $values[$name]] + $options;
            }
            foreach ($options as $key => $text) {
                $html .= '<option value="' . e($key) . '"' . ($value === (string) $key ? ' selected' : '') . '>' . e($text) . '</option>';
            }
            $html .= '</select>';
        }
        foreach ($errors->get($name) as $message) {
            $html .= '<div class="invalid-feedback">' . e($message) . '</div>';
        }

        return new \Illuminate\Support\HtmlString($html . '</div>');
    };
    $same = fn (array $list) => array_combine($list, $list);
@endphp

<style>
    .cp { max-width: 560px; margin: 0 auto; }
    .cp .card { margin-bottom: 16px; }
    .cp .form-control { width: 100%; font-size: 16px; padding: 12px 14px; } /* 16px stops phones zooming in */
    .cp-field { margin-bottom: 14px; }
    .cp .form-control.is-missing { border-color: #e8a020; background: #fffbeb; }
    .cp-missing { font-size: 10px; font-weight: 700; text-transform: uppercase; color: #92400e; background: #fef3c7; border-radius: 4px; padding: 2px 6px; margin-left: 6px; }
    .cp-who { display: flex; align-items: center; gap: 16px; }
    .cp-face { width: 88px; height: 88px; border-radius: 50%; object-fit: cover; border: 3px solid #e2e8f0; flex: none; }
    .cp-face-none { display: flex; align-items: center; justify-content: center; background: var(--primary); color: #fff; font-size: 32px; font-weight: 700; }
    .cp-name { font-size: 22px; font-weight: 700; color: #1e293b; line-height: 1.25; word-break: break-word; }
    .cp-id { font-family: monospace; font-size: 15px; color: #475569; }
    .cp-actions { display: flex; gap: 10px; flex-wrap: wrap; margin-bottom: 24px; }
    .cp-actions button { flex: 1; min-width: 150px; justify-content: center; padding: 14px; font-size: 15px; }
    .cp-find { display: flex; gap: 8px; margin-bottom: 16px; }
    .cp-find .form-control { flex: 1; min-width: 0; }
    .cp [hidden] { display: none !important; }
    .cp-buttons { display: flex; gap: 10px; }
    .cp-buttons button { flex: 1; min-width: 0; justify-content: center; text-align: center; padding: 14px 10px; font-size: 15px; }
    .cp-camera { margin-top: 14px; background: #0f172a; border-radius: 10px; overflow: hidden; }
    .cp-camera-who { color: #fff; padding: 10px 14px; font-weight: 700; font-size: 16px; }
    .cp-camera-who span { font-family: monospace; font-weight: 400; color: #cbd5e1; margin-left: 8px; }
    .cp-camera video, .cp-camera img { display: block; width: 100%; max-height: 60vh; object-fit: contain; }
    .cp-camera .cp-buttons { padding: 10px; }
    .cp-camera .btn-outline { background: #fff; }
</style>

<div class="cp">

    <form method="GET" action="{{ route('members.complete', $member) }}" class="cp-find" role="search">
        @foreach($queue as $key => $value)
            <input type="hidden" name="{{ $key }}" value="{{ $value }}">
        @endforeach
        <input type="search" name="find" value="{{ $find }}" class="form-control" placeholder="Name, ID, envelope, phone" aria-label="Find a member">
        <button type="submit" class="btn-outline"><i class="fas fa-search"></i> Find</button>
    </form>

    @if($found !== null)
    <div class="card">
        <div class="card-body">
            @forelse($found as $other)
                <a href="{{ route('members.complete', ['member' => $other] + $queue) }}" style="display:block; padding:10px 0; border-bottom:1px solid #f1f5f9; text-decoration:none; color:#1e293b;">
                    <strong>{{ $other->full_name }}</strong>
                    <span style="color:#64748b; font-size:13px;">{{ $other->member_id }}@if($other->phone) · {{ $other->phone }}@endif</span>
                </a>
            @empty
                <div style="color:#94a3b8;">Nobody found for “{{ $find }}”.</div>
            @endforelse
        </div>
    </div>
    @endif

    <div class="card">
        <div class="card-body">
            <div class="cp-who">
                @if($member->photo)
                    <img src="{{ \App\Support\Members\MemberPhotos::url($member, 'thumb') }}" alt="Photo of {{ $member->full_name }}" class="cp-face" id="cp-face">
                @else
                    <div class="cp-face cp-face-none" id="cp-face">{{ strtoupper(substr($member->first_name, 0, 1)) }}</div>
                @endif
                <div>
                    <div class="cp-name">{{ $member->full_name }}</div>
                    <div class="cp-id">{{ $member->member_id }}</div>
                    <a href="{{ route('members.show', $member) }}" style="font-size:13px;">View profile</a>
                </div>
            </div>
        </div>
    </div>

    <div class="card" id="cp-photo"
         data-save="{{ route('members.complete.photo', $member) }}"
         data-remove="{{ route('members.complete.photo.remove', $member) }}"
         data-name="{{ $member->full_name }}"
         data-initial="{{ strtoupper(substr($member->first_name, 0, 1)) }}">
        <div class="card-body">
            <div class="cp-buttons">
                <button type="button" id="cp-take" class="btn-primary"><i class="fas fa-camera"></i> Take photo</button>
                <button type="button" id="cp-choose" class="btn-outline"><i class="fas fa-image"></i> Choose from phone/computer</button>
            </div>
            {{-- No "capture" attribute: a phone then offers camera, gallery and files. --}}
            <input type="file" id="cp-file" accept="image/*" hidden>

            <div id="cp-camera" class="cp-camera" hidden>
                <div class="cp-camera-who">{{ $member->full_name }}<span>{{ $member->member_id }}</span></div>
                <video id="cp-video" autoplay playsinline muted></video>
                <img id="cp-shot" alt="The picture just taken" hidden>
                <div id="cp-live-buttons" class="cp-buttons">
                    <button type="button" id="cp-switch" class="btn-outline"><i class="fas fa-rotate"></i> Switch camera</button>
                    <button type="button" id="cp-capture" class="btn-primary"><i class="fas fa-circle-dot"></i> Capture</button>
                    <button type="button" class="btn-outline" data-cp-cancel>Cancel</button>
                </div>
                <div id="cp-shot-buttons" class="cp-buttons" hidden>
                    <button type="button" id="cp-retake" class="btn-outline">Retake</button>
                    <button type="button" id="cp-use" class="btn-primary"><i class="fas fa-check"></i> Use photo</button>
                    <button type="button" class="btn-outline" data-cp-cancel>Cancel</button>
                </div>
            </div>

            <div id="cp-status" role="status" aria-live="polite" style="margin-top:10px; font-size:14px; font-weight:600;"></div>
            <button type="button" id="cp-remove" style="background:none; border:none; color:#dc2626; cursor:pointer; padding:6px 0; font-size:13px;" @if(! $member->photo) hidden @endif>
                <i class="fas fa-trash"></i> Remove photo
            </button>
        </div>
    </div>

    @error('conflict')<div class="alert alert-danger">{{ $message }}</div>@enderror
    @if($errors->any() && ! $errors->has('conflict'))
        <div class="alert alert-danger">Nothing was saved. Please check the fields marked below.</div>
    @endif

    <p style="font-size:13px; color:#64748b; margin:0 0 12px;">
        A blank box never erases what is already on record. To clear a value, use the
        <a href="{{ route('members.edit', $member) }}">normal edit page</a>.
    </p>

    <form method="POST" action="{{ route('members.complete.save', ['member' => $member] + $queue) }}" novalidate>
        @csrf
        @method('PUT')
        <input type="hidden" name="version" value="{{ $version }}">
        @foreach($values as $name => $value)
            <input type="hidden" name="was[{{ $name }}]" value="{{ $value }}">
        @endforeach

        <div class="card"><div class="card-body">
            {{ $field('first_name', 'First name') }}
            {{ $field('other_name', 'Other names') }}
            {{ $field('last_name', 'Last name') }}
            {{ $field('envelope_number', 'Envelope number', 'text', null, 'maxlength="50"') }}
            {{ $field('gender', 'Gender', 'text', $same(['Male', 'Female'])) }}
            {{ $field('date_of_birth', 'Date of birth', 'date') }}
            {{ $field('marital_status', 'Marital status', 'text', $same(['Single', 'Married', 'Divorced', 'Widowed'])) }}
        </div></div>

        <div class="card"><div class="card-body">
            {{ $field('phone', 'Phone', 'tel') }}
            {{ $field('alt_phone', 'Alternative phone', 'tel') }}
            {{ $field('email', 'Email', 'email', null, 'autocapitalize="off"') }}
            {{ $field('residential_address', 'Residential address') }}
            {{ $field('digital_address', 'Digital address (Ghana Post GPS)') }}
        </div></div>

        <div class="card"><div class="card-body">
            {{ $field('occupation', 'Occupation') }}
            {{ $field('employer', 'Employer') }}
            {{ $field('emergency_contact_name', 'Emergency contact name') }}
            {{ $field('emergency_contact_phone', 'Emergency contact phone', 'tel') }}
        </div></div>

        <div class="card"><div class="card-body">
            {{ $field('date_joined', 'Date joined', 'date') }}
            {{ $field('date_baptized', 'Date baptised', 'date') }}
            {{ $field('family_id', 'Family', 'text', $families->pluck('family_name', 'id')->all()) }}
            @include('members._new-family')
            {{ $field('family_role', 'Role in family', 'text', $same(\App\Support\Families\FamilyRoles::options($member->family_role))) }}

            {{-- The hidden 0 lets an unticked box save as "allowed". --}}
            <input type="hidden" name="sms_opt_out" value="0">
            <label style="display:flex; gap:10px; align-items:center; font-size:15px; cursor:pointer;">
                <input type="checkbox" name="sms_opt_out" value="1" style="width:20px; height:20px;" @checked(old('sms_opt_out', $values['sms_opt_out']) === '1')>
                Do not send SMS
            </label>
            <div style="font-size:12px; color:#64748b; margin-top:6px;">Receipts and church texts go to the phone number above. Ticking this stops them.</div>
        </div></div>

        <div class="cp-actions">
            <button type="submit" name="then" value="profile" class="btn-outline"><i class="fas fa-save"></i> Save</button>
            <button type="submit" name="then" value="next" class="btn-primary">Save and next <i class="fas fa-arrow-right"></i></button>
        </div>
    </form>
</div>

<script src="{{ asset('js/member-photo.js') }}?v={{ filemtime(public_path('js/member-photo.js')) }}"></script>

@endsection
