@extends('layouts.app')

@section('title', 'Record several payments')

@section('content')

@php
    $lines = array_values(old('lines', [[], []]));
    $lineErrors = [];
    foreach ($lines as $i => $line) {
        foreach (['type', 'account_id', 'amount', 'description', 'harvest_id', 'pledge_id', 'accept_increase'] as $field) {
            foreach ($errors->get("lines.{$i}.{$field}") as $message) {
                $lineErrors[$i][] = $message;
            }
        }
    }
@endphp

<div style="margin-bottom:20px;">
    <a href="{{ route('finance.index') }}" style="color:#64748b; font-size:13px; text-decoration:none;">
        <i class="fas fa-arrow-left"></i> Back to Finance
    </a>
    <h2 style="font-size:20px; font-weight:700; color:#1e293b; margin-top:4px;">Record several payments</h2>
    <p style="font-size:13px; color:#64748b; margin-top:2px;">One member paying for more than one thing at once, for example a tithe and harvest. All the payments go on one receipt.</p>
</div>

@if($errors->any())
<div role="alert" style="margin-bottom:20px; padding:14px 18px; background:#fef2f2; border:1px solid #fecaca; border-radius:8px; color:#b91c1c; font-size:14px;">
    <i class="fas fa-exclamation-circle" style="margin-right:6px;"></i>Nothing was saved. Please check the fields marked below.
    @error('lines')<div style="margin-top:6px;">{{ $message }}</div>@enderror
</div>
@endif

<form method="POST" action="{{ route('finance.receipts.store') }}" id="receipt-form">
@csrf
<input type="hidden" name="form_token" value="{{ old('form_token', (string) \Illuminate\Support\Str::uuid()) }}">

<div class="card" style="margin-bottom:20px;">
    <div class="card-header">
        <div class="card-title"><i class="fas fa-user" style="color:#2563eb; margin-right:8px;"></i>For the whole receipt</div>
    </div>
    <div class="card-body">
        <div class="grid-3">
            <div>
                <label class="form-label" for="member_id">Member <span style="color:red;">*</span></label>
                <select name="member_id" id="member_id" class="form-control {{ $errors->has('member_id') ? 'is-invalid' : '' }}">
                    <option value="">Select member</option>
                    @foreach($members as $member)
                        <option value="{{ $member->id }}" {{ (string) old('member_id') === (string) $member->id ? 'selected' : '' }}>{{ $member->full_name }} ({{ $member->member_id }})</option>
                    @endforeach
                </select>
                @error('member_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div>
                <label class="form-label" for="transaction_date">Date <span style="color:red;">*</span></label>
                <input type="date" name="transaction_date" id="transaction_date" value="{{ old('transaction_date', now()->toDateString()) }}" class="form-control {{ $errors->has('transaction_date') ? 'is-invalid' : '' }}">
                @error('transaction_date')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div>
                <label class="form-label" for="church_service_id">Related service</label>
                <select name="church_service_id" id="church_service_id" class="form-control">
                    <option value="">Not linked to a service</option>
                    @foreach($services as $service)
                        <option value="{{ $service->id }}" {{ (string) old('church_service_id') === (string) $service->id ? 'selected' : '' }}>{{ $service->name }} — {{ $service->service_date->format('M d, Y') }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="form-label" for="payment_method">Payment method <span style="color:red;">*</span></label>
                <select name="payment_method" id="payment_method" class="form-control {{ $errors->has('payment_method') ? 'is-invalid' : '' }}">
                    @foreach(['Cash','Mobile Money','Bank Transfer','Cheque','Other'] as $method)
                        <option value="{{ $method }}" {{ old('payment_method', 'Cash') === $method ? 'selected' : '' }}>{{ $method }}</option>
                    @endforeach
                </select>
                @error('payment_method')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div>
                <label class="form-label" for="cash_account_id">Paid into (cash or bank) <span style="color:red;">*</span></label>
                <select name="cash_account_id" id="cash_account_id" class="form-control {{ $errors->has('cash_account_id') ? 'is-invalid' : '' }}">
                    <option value="">Select cash / bank account</option>
                    @foreach($cashAccounts as $ca)
                        <option value="{{ $ca->id }}" {{ (string) old('cash_account_id') === (string) $ca->id ? 'selected' : '' }}>{{ $ca->code }} — {{ $ca->name }}</option>
                    @endforeach
                </select>
                @error('cash_account_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div data-method="Mobile Money" hidden>
                <label class="form-label" for="mobile_money_number">Mobile money number</label>
                <input type="text" name="mobile_money_number" id="mobile_money_number" value="{{ old('mobile_money_number') }}" maxlength="20" class="form-control">
            </div>
            <div data-method="Cheque" hidden>
                <label class="form-label" for="cheque_number">Cheque number</label>
                <input type="text" name="cheque_number" id="cheque_number" value="{{ old('cheque_number') }}" maxlength="50" class="form-control">
            </div>
            <div data-method="Cheque Bank Transfer" hidden>
                <label class="form-label" for="bank_name">Bank name</label>
                <input type="text" name="bank_name" id="bank_name" value="{{ old('bank_name') }}" maxlength="255" class="form-control">
            </div>
        </div>
    </div>
</div>

<div class="card" style="margin-bottom:20px;">
    <div class="card-header">
        <div class="card-title"><i class="fas fa-list" style="color:#16a34a; margin-right:8px;"></i>Payments on this receipt</div>
    </div>
    <div class="card-body">
        <div id="receipt-lines"></div>
        <div style="display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap;">
            <button type="button" class="btn-outline btn-sm" id="add-line"><i class="fas fa-plus"></i> Add another payment</button>
            <div style="font-size:15px; font-weight:700; color:#1e293b;">Receipt total: GH₵ <span id="receipt-total">0.00</span></div>
        </div>
    </div>
</div>

<div style="display:flex; gap:10px;">
    <button type="submit" class="btn-primary" id="save-receipt"><i class="fas fa-save"></i> Save receipt</button>
    <a href="{{ route('finance.index') }}" class="btn-outline">Cancel</a>
</div>
</form>

<template id="line-template">
    <fieldset class="receipt-line" style="border:1px solid #e2e8f0; border-radius:8px; padding:12px 14px; margin-bottom:14px;">
        <legend style="font-size:12px; font-weight:700; color:#64748b; padding:0 6px;">Payment <span data-number></span></legend>
        <div role="alert" data-errors hidden style="margin-bottom:10px; color:#b91c1c; font-size:13px;"></div>
        <div class="grid-3">
            <div>
                <label class="form-label">Type <span style="color:red;">*</span></label>
                <select data-field="type" class="form-control">
                    <option value="">Select type</option>
                    @foreach($types as $type)
                        <option value="{{ $type }}">{{ $type }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="form-label">Post to account <span style="color:red;">*</span></label>
                <select data-field="account_id" class="form-control"></select>
            </div>
            <div>
                <label class="form-label">Amount (GHS) <span style="color:red;">*</span></label>
                <input type="number" data-field="amount" step="0.01" min="0.01" class="form-control">
            </div>
            <div data-harvest hidden>
                <label class="form-label">Harvest campaign <span style="color:red;">*</span></label>
                <select data-field="harvest_id" class="form-control">
                    <option value="">Select harvest</option>
                    @foreach($harvests as $h)
                        <option value="{{ $h->id }}">{{ $h->name }} ({{ $h->year }})</option>
                    @endforeach
                </select>
            </div>
            <div data-harvest hidden style="grid-column:span 2;">
                <label class="form-label">Pledge</label>
                <select data-field="pledge_id" class="form-control">
                    <option value="">Choose the member and the harvest first</option>
                </select>
                <small data-pledge-note style="display:block; color:#b45309; font-size:12px; margin-top:4px;"></small>
                <label data-increase hidden style="display:none; gap:8px; align-items:flex-start; margin-top:8px; font-size:13px; color:#b45309;">
                    <input type="checkbox" data-field="accept_increase" value="1" style="margin-top:3px;">
                    <span>Accept pledge increase: this is more than the balance, and the pledge will be raised to what has been paid.</span>
                </label>
            </div>
            <div style="grid-column:1 / -1;">
                <label class="form-label">Note</label>
                <input type="text" data-field="description" maxlength="1000" class="form-control">
            </div>
        </div>
        <div style="text-align:right; margin-top:8px;">
            <button type="button" class="btn-outline btn-sm" data-remove><i class="fas fa-times"></i> Remove this payment</button>
        </div>
    </fieldset>
</template>

<script>
(function () {
    const form     = document.getElementById('receipt-form');
    const holder   = document.getElementById('receipt-lines');
    const template = document.getElementById('line-template');
    const member   = document.getElementById('member_id');
    const method   = document.getElementById('payment_method');
    const save     = document.getElementById('save-receipt');
    const options  = @json($options);
    const byType   = @json((object) $typeAccounts);
    const url      = @json(route('finance.harvest-pledges'));
    const oldLines = @json($lines);
    const oldErrs  = @json((object) $lineErrors);
    const money    = n => Number(n).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const field    = (line, name) => line.querySelector('[data-field="' + name + '"]');

    function fillAccounts(line, selected) {
        const type   = field(line, 'type').value;
        const select = field(line, 'account_id');
        const ids    = byType[type] || null;
        const list   = type ? options.filter(a => ids === null || ids.includes(a.id)) : [];
        select.innerHTML = '';
        select.add(new Option(type ? 'Select account' : 'Choose a type first', ''));
        list.forEach(a => select.add(new Option(a.label, a.id)));
        select.value = selected ? String(selected) : (list.length === 1 ? String(list[0].id) : '');
    }

    function increase(line) {
        const option = field(line, 'pledge_id').selectedOptions[0];
        const label  = line.querySelector('[data-increase]');
        const over   = field(line, 'type').value === 'Harvest' && option && option.dataset.balance !== undefined
            && Math.round(Number(field(line, 'amount').value) * 100) > Math.round(Number(option.dataset.balance) * 100);
        label.hidden = !over;
        label.style.display = over ? 'flex' : 'none';
        if (!over) field(line, 'accept_increase').checked = false;
    }

    function loadPledges(line, selected) {
        const harvest = field(line, 'harvest_id').value;
        const select  = field(line, 'pledge_id');
        const note    = line.querySelector('[data-pledge-note]');
        const request = line.request = (line.request || 0) + 1;
        const only = (value, label) => { select.innerHTML = ''; select.add(new Option(label, value)); };
        note.textContent = '';
        if (field(line, 'type').value !== 'Harvest' || !harvest || !member.value) {
            only('', 'Choose the member and the harvest first');
            increase(line);
            return;
        }
        only(selected || '', 'Loading…');
        fetch(url + '?' + new URLSearchParams({ harvest_id: harvest, member_id: member.value }), { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
            .then(r => r.ok ? r.json() : Promise.reject())
            .then(data => {
                if (request !== line.request) return;
                const own   = data.pledges.filter(p => p.match === 'own');
                const named = data.pledges.filter(p => p.match === 'name');
                select.innerHTML = '';
                if (own.length > 1) select.add(new Option('Choose which pledge', ''));
                own.forEach(p => {
                    const option = new Option(p.reference + ': pledged ' + money(p.pledged) + ', paid ' + money(p.paid) + ', balance ' + money(p.balance), p.id);
                    option.dataset.balance = p.balance;
                    select.add(option);
                });
                if (own.length === 0) {
                    if (named.length) {
                        select.add(new Option('Choose how to record this', ''));
                        note.textContent = named.map(p => p.reference).join(', ') + ' is recorded under a name only and may be this member\'s. To pay into it, record this harvest payment on its own with Record Transaction.';
                    }
                    select.add(new Option('Record as a harvest giver (no pledge)', 'giver'));
                }
                if (selected && Array.from(select.options).some(o => o.value === String(selected))) select.value = String(selected);
                increase(line);
            })
            .catch(() => { if (request === line.request) only('', 'Could not load the pledges. A single pledge is picked automatically.'); });
    }

    function harvestFields(line) {
        const on = field(line, 'type').value === 'Harvest';
        line.querySelectorAll('[data-harvest]').forEach(el => el.hidden = !on);
    }

    function refresh() {
        const all = holder.querySelectorAll('.receipt-line');
        let total = 0;
        all.forEach((line, i) => {
            line.querySelector('[data-number]').textContent = i + 1;
            line.querySelectorAll('[data-field]').forEach(el => el.name = 'lines[' + i + '][' + el.dataset.field + ']');
            line.querySelector('[data-remove]').hidden = all.length <= 2;
            total += Math.round((Number(field(line, 'amount').value) || 0) * 100);
        });
        document.getElementById('receipt-total').textContent = money(total / 100);
    }

    function add(values, problems) {
        const line = template.content.firstElementChild.cloneNode(true);
        field(line, 'type').value = values.type || '';
        fillAccounts(line, values.account_id);
        field(line, 'amount').value = values.amount || '';
        field(line, 'description').value = values.description || '';
        field(line, 'harvest_id').value = values.harvest_id || '';
        harvestFields(line);
        loadPledges(line, values.pledge_id);
        if (values.accept_increase) {
            const label = line.querySelector('[data-increase]');
            field(line, 'accept_increase').checked = true;
            label.hidden = false;
            label.style.display = 'flex';
        }
        if (problems && problems.length) {
            const box = line.querySelector('[data-errors]');
            box.hidden = false;
            problems.forEach(message => { const p = document.createElement('div'); p.textContent = message; box.appendChild(p); });
            line.style.borderColor = '#fca5a5';
        }

        field(line, 'type').addEventListener('change', () => { fillAccounts(line); harvestFields(line); loadPledges(line); });
        field(line, 'harvest_id').addEventListener('change', () => loadPledges(line));
        field(line, 'pledge_id').addEventListener('change', () => increase(line));
        field(line, 'amount').addEventListener('input', () => { increase(line); refresh(); });
        line.querySelector('[data-remove]').addEventListener('click', () => { line.remove(); refresh(); });
        holder.appendChild(line);
        refresh();
    }

    function methodFields() {
        form.querySelectorAll('[data-method]').forEach(el => el.hidden = !el.dataset.method.includes(method.value));
    }

    oldLines.forEach((values, i) => add(values || {}, oldErrs[i]));
    document.getElementById('add-line').addEventListener('click', () => add({}));
    member.addEventListener('change', () => holder.querySelectorAll('.receipt-line').forEach(line => loadPledges(line)));
    method.addEventListener('change', methodFields);
    methodFields();

    form.addEventListener('submit', event => {
        if (save.disabled) { event.preventDefault(); return; }
        save.disabled = true;
    });
    // Coming back with the browser's Back button: let it be pressed again (the token stops a second receipt).
    window.addEventListener('pageshow', () => { save.disabled = false; });
})();
</script>

@endsection
