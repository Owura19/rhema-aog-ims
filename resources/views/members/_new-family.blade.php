{{-- "Start a new family": makes the family and puts the member in it on the same save. --}}
@can('edit members')
    <div>
        <label class="form-label" for="new_family_name">Or start a new family</label>
        <input type="text" id="new_family_name" name="new_family_name" value="{{ old('new_family_name') }}"
               class="form-control" maxlength="255" placeholder="e.g. Mensah Family" autocomplete="off">
        <div style="font-size:12px; color:#64748b; margin-top:4px;">Leave empty to use the Family list above. If you fill this in, the new family is used.</div>
        @error('new_family_name')
            <div style="color:#b91c1c; font-size:13px; margin-top:4px;">{{ $message }}</div>
        @enderror
        @if(session('duplicate') || old('confirm_new_family'))
            <label style="display:flex; gap:8px; align-items:center; font-size:14px; margin-top:6px; cursor:pointer;">
                <input type="checkbox" name="confirm_new_family" value="1" @checked(old('confirm_new_family'))>
                Create it anyway
            </label>
        @endif
    </div>
@endcan
