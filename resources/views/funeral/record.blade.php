@extends('layouts.app')

@section('title', 'Record funeral dues')

@php
    $mon = fn (?string $p) => $p ? \Carbon\Carbon::createFromFormat('!Y-m', $p)->format('M Y') : '—';
    $cedi = fn ($cents) => 'GH₵ '.number_format($cents / 100, 2);
    $notice = 'padding:10px 14px; border-radius:8px; font-size:13px; margin-bottom:12px;';
    $label = 'font-size:12px; color:#64748b; font-weight:600; display:block; margin-bottom:3px;';
    $kinds = ['arrears' => 'Arrears', 'current' => 'This month', 'advance' => 'Ahead'];
@endphp

@section('content')
<h2 style="font-size:20px; font-weight:700; color:#1e293b; margin-bottom:12px;">Record funeral dues</h2>
@if($recordingEnabled)
<div style="{{ $notice }} background:#eff6ff; color:#1e40af;">Check the split below. Nothing is saved until you press the Save button under it.</div>
@else
<div style="{{ $notice }} background:#eff6ff; color:#1e40af;">This is a preview. It shows how an amount would be split across months. Nothing you enter here is saved.</div>
@endif

<div class="card" style="margin-bottom:20px;">
    <div class="card-header"><div class="card-title">Find a member</div></div>
    <div class="card-body">
        <form method="GET" action="{{ route('funeral.record') }}" class="filter-bar">
            <input type="search" name="q" value="{{ $q }}" placeholder="Funeral number or name" class="form-control" style="width:260px; max-width:100%;" aria-label="Find a funeral member" maxlength="100">
            <button type="submit" class="btn-outline"><i class="fas fa-search"></i></button>
        </form>
        @if($q !== '')
            @if($results === [])
                <div style="color:#94a3b8; margin-top:10px;">Nobody matches that.</div>
            @else
                <div style="overflow-x:auto; margin-top:10px;">
                    <table class="table">
                        <thead><tr><th>Funeral no.</th><th>Name</th><th>Status</th><th></th></tr></thead>
                        <tbody>
                        @foreach($results as $r)
                            <tr>
                                <td>{{ $r['no'] ?? '—' }}</td><td style="font-weight:600;">{{ $r['name'] }}</td><td>{{ $r['status'] }}</td>
                                <td><a href="{{ isset($r['person']) ? route('funeral.record', ['person' => $r['person']]) : route('funeral.record', ['m' => $r['id']]) }}" class="btn-outline btn-sm">Select</a></td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                @if(count($results) === 10)<div style="font-size:12px; color:#94a3b8; margin-top:6px;">Showing the first 10. Type more of the name or the funeral number to narrow it.</div>@endif
            @endif
        @endif
    </div>
</div>

@if($notFound)
    <div style="{{ $notice }} background:#fef3c7; color:#92400e;">That member was not found.</div>
@endif

@if($person)
<div class="card" style="margin-bottom:20px;">
    <div class="card-header"><div class="card-title">{{ $person['name'] }}</div><span style="font-size:12px; color:#64748b;">{{ $person['status'] }}</span></div>
    <div class="card-body">
        @if(! $person['canEnrol'])
            <div style="{{ $notice }} background:#fef3c7; color:#92400e; margin-bottom:0;">Not on the funeral list yet, or not linked. Ask the Funeral Officer to check.</div>
        @elseif($person['deceased'])
            <div style="{{ $notice }} background:#fee2e2; color:#991b1b; margin-bottom:0;">This member is marked Deceased and cannot be enrolled.</div>
        @else
            <div style="font-size:13px; color:#475569; margin-bottom:10px;">This church member has no funeral record yet.</div>
            <a href="{{ route('funeral.enrol.preview', ['person' => $person['id']]) }}" class="btn-primary">Enrol in the funeral list</a>
        @endif
    </div>
</div>
@endif

@if($member)
<div class="card" style="margin-bottom:20px;">
    <div class="card-header">
        <div class="card-title">Funeral member no. {{ $member['no'] }} · {{ $member['name'] }}</div>
        @include('funeral._standing_badge', ['verdict' => $member['verdict']])
    </div>
    <div class="card-body">
        @if($member['blocked'] === 'needs_review')
            <div style="{{ $notice }} background:#fef3c7; color:#92400e;">This member is marked not active and has no date of leaving, so dues cannot be recorded until that is fixed.
                @if($canFix) <a href="{{ route('funeral.show', $member['id']) }}" style="font-weight:700;">Open the membership to fix it</a>@endif</div>
        @elseif($member['blocked'] === 'start_needed')
            <div style="{{ $notice }} background:#fef3c7; color:#92400e;">This member has no dues start month on record, so dues cannot be recorded until one is set.
                @if($canFix) <a href="{{ route('funeral.show', $member['id']) }}" style="font-weight:700;">Open the membership to set it</a>@endif</div>
        @else
            @if($member['withdrawal_month'])
                <div style="{{ $notice }} background:#f1f5f9; color:#475569;">Withdrew {{ $mon($member['withdrawal_month']) }}. Dues can be recorded up to that month only.</div>
            @endif

            @if($member['arrears_months'] > 0)
                <div style="font-weight:600; font-size:14px; margin-bottom:6px;">Unpaid months ({{ $member['arrears_months'] }}) · {{ 'GH₵ '.number_format((float) $member['arrears_amount'], 2) }}</div>
                <div style="overflow:auto; max-height:320px; margin-bottom:10px;">
                    <table class="table">
                        <thead><tr><th>Month</th><th>Owed</th><th>Paid</th><th>Short</th></tr></thead>
                        <tbody>
                        @foreach($member['unpaid'] as $u)
                            <tr><td>{{ $mon($u['period']) }}</td><td>GH₵ {{ number_format((float) $u['owed'], 2) }}</td><td>GH₵ {{ number_format((float) $u['paid'], 2) }}</td><td>GH₵ {{ number_format((float) $u['short'], 2) }}</td></tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                <div style="margin-bottom:10px;"><a href="{{ route('funeral.record', ['m' => $member['id'], 'amount' => $member['arrears_amount'], 'date' => $form['date'], 'method' => $form['method'], 'preview' => 1]) }}" class="btn-outline btn-sm">Pay all arrears: GH₵ {{ number_format((float) $member['arrears_amount'], 2) }}</a></div>
            @else
                <div style="{{ $notice }} background:#dcfce7; color:#166534;">No unpaid months.</div>
            @endif
            @if($member['paid_through'])
                <div style="font-size:13px; color:#475569; margin-bottom:8px;">Paid through {{ $mon($member['paid_through']) }}</div>
            @endif
            @if($member['levies_unpaid'] > 0)
                <div style="font-size:13px; color:#475569; margin-bottom:8px;">Unpaid levies: {{ $member['levies_unpaid'] }} · GH₵ {{ number_format((float) $member['levies_unpaid_amount'], 2) }}. Levies are not taken on this screen.</div>
            @endif

            <form method="GET" action="{{ route('funeral.record') }}" class="filter-bar" style="margin-top:12px;">
                <input type="hidden" name="m" value="{{ $member['id'] }}">
                <input type="hidden" name="preview" value="1">
                <div><label for="rec-amount" style="{{ $label }}">Amount (GH₵)</label><input type="text" inputmode="decimal" id="rec-amount" name="amount" value="{{ $form['amount'] }}" class="form-control" style="width:130px;" autocomplete="off"></div>
                <div><label for="rec-date" style="{{ $label }}">Payment date</label><input type="date" id="rec-date" name="date" value="{{ $form['date'] }}" min="{{ $dateMin }}" max="{{ $dateMax }}" class="form-control"></div>
                <div><label for="rec-method" style="{{ $label }}">Paid by</label>
                    <select id="rec-method" name="method" class="form-control">
                        @foreach($methods as $method)
                            <option value="{{ $method }}" {{ $form['method'] === $method ? 'selected' : '' }}>{{ ucwords(strtolower(str_replace('_', ' ', $method))) }}</option>
                        @endforeach
                    </select></div>
                <div><label for="rec-notes" style="{{ $label }}">Notes</label><input type="text" id="rec-notes" name="notes" value="{{ $form['notes'] }}" maxlength="500" class="form-control" style="width:220px; max-width:100%;"></div>
                <div style="align-self:flex-end;"><button type="submit" class="btn-outline">Preview</button></div>
            </form>
        @endif
    </div>
</div>

@if($preview)
<div class="card">
    <div class="card-header"><div class="card-title">How this would be split</div></div>
    <div class="card-body">
        @if($preview['errors'])
            <div style="{{ $notice }} background:#fee2e2; color:#991b1b;">
                @foreach($preview['errors'] as $message)<div>{{ $message }}</div>@endforeach
            </div>
        @endif
        @if($preview['valid'])
            <div style="overflow-x:auto;">
                <table class="table">
                    <thead><tr><th>Month</th><th>For</th><th>Rate</th><th>Already paid</th><th>This payment</th><th>Month then</th></tr></thead>
                    <tbody>
                    @foreach($preview['lines'] as $line)
                        <tr>
                            <td>{{ $mon($line['period']) }}</td><td>{{ $kinds[$line['kind']] }}</td><td>{{ $cedi($line['rate_cents']) }}</td><td>{{ $cedi($line['paid_cents']) }}</td>
                            <td style="font-weight:700;">{{ $cedi($line['pay_cents']) }}</td>
                            <td>{{ $line['completes'] ? 'Paid in full' : 'Part payment: '.$cedi($line['after_cents']).' of '.$cedi($line['rate_cents']) }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                    <tfoot><tr><td colspan="4" style="font-weight:700;">Total</td><td style="font-weight:700;">{{ $cedi($preview['allocated']) }}</td><td></td></tr></tfoot>
                </table>
            </div>
            @php
                $closed = collect($preview['lines'])->where('completes', true)->pluck('period')->all();
                $left = collect($member['unpaid'])->pluck('period')->reject(fn ($p) => in_array($p, $closed, true))->count();
            @endphp
            <div style="font-size:13px; color:#475569; margin:10px 0;">Pays {{ $mon($preview['first']) }}{{ $preview['first'] !== $preview['last'] ? ' to '.$mon($preview['last']) : '' }}.
                Unpaid months left after this payment: {{ $left }}.</div>
            @if($recordingEnabled)
                <form method="POST" action="{{ route('funeral.record.store') }}">
                    @csrf
                    <input type="hidden" name="m" value="{{ $member['id'] }}">
                    <input type="hidden" name="amount" value="{{ $form['amount'] }}">
                    <input type="hidden" name="date" value="{{ $form['date'] }}">
                    <input type="hidden" name="method" value="{{ $form['method'] }}">
                    <input type="hidden" name="notes" value="{{ $form['notes'] }}">
                    <input type="hidden" name="form_token" value="{{ $preview['token'] }}">
                    <input type="hidden" name="expected" value="{{ $preview['fingerprint'] }}">
                    <button type="submit" class="btn-primary" onclick="this.disabled=true; this.form.submit();">Save payment</button>
                </form>
            @else
                <div style="{{ $notice }} background:#f1f5f9; color:#475569; margin-bottom:0;">Recording is not switched on yet. Nothing has been saved.</div>
            @endif
        @endif
    </div>
</div>
@endif
@endif
@endsection
