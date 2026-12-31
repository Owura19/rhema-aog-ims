{{-- Withdraw / reinstate / set the dues start month. manage funeral only (the caller wraps it in @can). No phone, no Rhema member ID. --}}
@php
    $withdrawn = $membership->withdrawal_date !== null;
    $isActive = $membership->is_active && ! $withdrawn;
    $canWithdraw = ! $withdrawn;          // active, or marked not active with no date of leaving (needs review)
    $canReinstate = ! $isActive;
    $earliest = \App\Services\Funeral\FuneralMembershipActions::EARLIEST_START;
    $latest = \App\Services\Funeral\FuneralMembershipActions::latestStart();
    $label = 'font-size:12px; color:#64748b; font-weight:600; display:block; margin-bottom:3px;';
    $hasStart = \App\Services\Funeral\FuneralLevyRule::validMonth($membership->dues_start);
    // Someone who left: start again from this month. Someone who never left (needs review): keep the start month on record.
    // No valid start month on record: a new one is the only choice.
    $defaultChoice = (! $withdrawn && $hasStart) ? 'keep' : 'new';
    $choice = old('start_choice', $defaultChoice);
    $kept = 'Levies already on record are kept and still count, even if the new month or date would not have charged them.';
@endphp

@if($levyPreview && $levyPreview['to_add'] > 0)
    <div class="alert alert-warning" style="margin-bottom:16px;">
        {{ $levyPreview['to_add'] === 1 ? '1 levy from an earlier funeral is not on record yet.' : $levyPreview['to_add'].' levies from earlier funerals are not on record yet.' }}
        <a href="{{ route('funeral.levies.preview', $membership) }}" style="font-weight:700;">Review and add</a>
    </div>
@endif

@if($canWithdraw)
<div class="card" style="margin-bottom:20px;" id="withdraw-form">
    <div class="card-header"><div class="card-title">{{ $isActive ? 'Withdraw' : 'Set date left' }}</div></div>
    <div class="card-body">
        <div style="font-size:13px; color:#64748b; margin-bottom:10px;">
            @if($isActive)
                Record that this member has left the funeral scheme. Dues and levies count up to the month they left.
            @else
                This member is marked not active but has no date of leaving. Give the date they left; nothing is counted until you do.
            @endif
            {{ $kept }}
        </div>
        <form method="POST" action="{{ route('funeral.withdraw', $membership) }}" class="filter-bar">
            @csrf
            <div><label for="withdraw-date" style="{{ $label }}">Date left</label><input type="date" id="withdraw-date" name="date" required max="{{ now()->toDateString() }}" value="{{ old('date') }}" class="form-control"></div>
            <div><label for="withdraw-reason" style="{{ $label }}">Reason</label><input type="text" id="withdraw-reason" name="reason" required maxlength="500" value="{{ old('reason') }}" class="form-control" style="width:300px; max-width:100%;"></div>
            <div style="align-self:flex-end;"><button type="submit" class="btn-outline" onclick="return confirm('Record that this member has left?')">{{ $isActive ? 'Withdraw' : 'Save date left' }}</button></div>
        </form>
    </div>
</div>
@endif

@if($canReinstate)
<div class="card" style="margin-bottom:20px;" id="reinstate-form">
    <div class="card-header"><div class="card-title">{{ $withdrawn ? 'Reinstate' : 'Actually active' }}</div></div>
    <div class="card-body">
        <div style="font-size:13px; color:#64748b; margin-bottom:10px;">
            {{ $withdrawn ? 'Clear the withdrawal and make this member active again.' : 'This member is marked not active but should be counted as active.' }}
            Choose when dues start again.
        </div>
        <form method="POST" action="{{ route('funeral.reinstate', $membership) }}">
            @csrf
            <div style="margin-bottom:8px;">
                <label style="display:block; font-size:14px;"><input type="radio" name="start_choice" value="new" {{ $choice === 'new' || ! $hasStart ? 'checked' : '' }}> Dues start again from
                    <input type="month" name="start_month" min="{{ $earliest }}" max="{{ $latest }}" value="{{ old('start_month', now()->format('Y-m')) }}" class="form-control" style="display:inline-block; width:auto;" aria-label="New dues start month"></label>
                @if($hasStart)
                    <label style="display:block; font-size:14px; margin-top:6px;"><input type="radio" name="start_choice" value="keep" {{ $choice === 'keep' ? 'checked' : '' }}> Keep the old start month ({{ $membership->dues_start }})</label>
                    @if($withdrawn)
                        <div style="font-size:12px; color:#92400e; margin:4px 0 0 22px;">Keeping the old start month ({{ $membership->dues_start }}) means every month since they left will show as owed.</div>
                    @endif
                @endif
            </div>
            <div class="filter-bar">
                <div><label for="reinstate-reason" style="{{ $label }}">Reason</label><input type="text" id="reinstate-reason" name="reason" required maxlength="500" value="{{ old('reason') }}" class="form-control" style="width:300px; max-width:100%;"></div>
                <div style="align-self:flex-end;"><button type="submit" class="btn-outline">{{ $withdrawn ? 'Reinstate' : 'Mark active' }}</button></div>
            </div>
        </form>
    </div>
</div>
@endif

<div class="card" style="margin-bottom:20px;" id="start-form">
    <div class="card-header"><div class="card-title">Dues start month</div></div>
    <div class="card-body">
        <div style="font-size:13px; color:#64748b; margin-bottom:10px;">Currently {{ $membership->dues_start ?? 'not set' }}. Dues and levies count from this month. {{ $kept }}</div>
        <form method="POST" action="{{ route('funeral.start', $membership) }}" class="filter-bar">
            @csrf
            <div><label for="start-month" style="{{ $label }}">New start month</label><input type="month" id="start-month" name="month" required min="{{ $earliest }}" max="{{ $latest }}" value="{{ old('month', $membership->dues_start) }}" class="form-control"></div>
            <div><label for="start-reason" style="{{ $label }}">Reason</label><input type="text" id="start-reason" name="reason" required maxlength="500" value="{{ old('reason') }}" class="form-control" style="width:300px; max-width:100%;"></div>
            <div style="align-self:flex-end;"><button type="submit" class="btn-outline">Save start month</button></div>
        </form>
    </div>
</div>
