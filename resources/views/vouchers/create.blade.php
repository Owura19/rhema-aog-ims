@extends('layouts.app')

@section('title', 'New Payment Voucher')

@section('content')

<div style="margin-bottom:20px;">
    <a href="{{ route('vouchers.index') }}" style="color:#64748b; font-size:13px; text-decoration:none;"><i class="fas fa-arrow-left"></i> Back to Vouchers</a>
    <h2 style="font-size:20px; font-weight:700; color:#1e293b; margin-top:4px;">Raise Payment Voucher</h2>
</div>

@if(session('error'))<div class="alert alert-danger" style="margin-bottom:16px;">{{ session('error') }}</div>@endif
@if($errors->any())<div class="alert alert-danger" style="margin-bottom:16px;">@foreach($errors->all() as $e)<div>{{ $e }}</div>@endforeach</div>@endif

<form method="POST" action="{{ route('vouchers.store') }}">
@csrf
<div class="card" style="margin-bottom:20px;max-width:820px;">
    <div class="card-header"><div class="card-title"><i class="fas fa-file-invoice-dollar" style="color:#16a34a;margin-right:8px;"></i>Voucher Details</div></div>
    <div class="card-body">
        <div style="display:grid;grid-template-columns:repeat(2,1fr);gap:20px;">

            <div>
                <label class="form-label">Voucher Date <span style="color:red;">*</span></label>
                <input type="date" name="voucher_date" value="{{ old('voucher_date', now()->toDateString()) }}" class="form-control" required>
            </div>

            <div style="grid-column:span 2;">
                <label class="form-label" for="paper_voucher_no">Paper voucher no.</label>
                <input type="text" name="paper_voucher_no" id="paper_voucher_no" value="{{ old('paper_voucher_no') }}" maxlength="30" class="form-control {{ $errors->has('paper_voucher_no') ? 'is-invalid' : '' }}">
                <div style="font-size:12px;color:#94a3b8;margin-top:4px;">The number written on the paper voucher</div>
                @error('paper_voucher_no')<div style="font-size:12px;color:#b91c1c;margin-top:4px;">{{ $message }}</div>@enderror
            </div>

            <div>
                <label class="form-label"><span id="payee-label">Payee (Pay To)</span> <span style="color:red;">*</span></label>
                <input type="text" name="payee" id="payee" value="{{ old('payee') }}" class="form-control" placeholder="Who is being paid" required>
            </div>

            <div style="grid-column:span 2;">
                <label class="form-label">Description / Purpose <span style="color:red;">*</span></label>
                <textarea name="description" class="form-control" rows="2" placeholder="What is this payment for?" required>{{ old('description') }}</textarea>
            </div>

            <div>
                <label class="form-label">Category <span style="color:red;">*</span></label>
                <select name="category" id="category" class="form-control" required>
                    @foreach(['Expense' => 'Expense', 'Asset' => 'Asset (newly acquired)', 'Transfer' => 'Bank Transfer'] as $value => $text)
                    <option value="{{ $value }}" @selected(old('category') === $value)>{{ $text }}</option>
                    @endforeach
                </select>
            </div>

            <div id="account-field">
                <label class="form-label"><span id="account-label">Charge to Account</span> <span style="color:red;">*</span></label>
                <select name="account_id" id="account_id" class="form-control" required>
                    <option value="">Select account</option>
                    @foreach($accounts as $a)
                    <option value="{{ $a->id }}" data-type="{{ $a->type }}" @if($cashIds->contains($a->id)) data-cash @endif @if($transferIds->contains($a->id)) data-transfer @endif @selected(old('account_id') == $a->id)>{{ $a->code }} — {{ $a->name }} ({{ $a->type }})</option>
                    @endforeach
                </select>
                <div id="same-account" style="display:none;font-size:12px;color:#b91c1c;margin-top:4px;">The From and To accounts must be different.</div>
                @error('account_id')<div style="font-size:12px;color:#b91c1c;margin-top:4px;">{{ $message }}</div>@enderror
            </div>

            <div id="cash-field">
                <label class="form-label"><span id="cash-label">Pay From (Cash / Bank)</span> <span style="color:red;">*</span></label>
                <select name="cash_account_id" id="cash_account_id" class="form-control" required>
                    <option value="">Select cash / bank</option>
                    @foreach($cashAccounts as $ca)
                    <option value="{{ $ca->id }}" @if($transferIds->contains($ca->id)) data-transfer @endif @selected(old('cash_account_id') == $ca->id)>{{ $ca->code }} — {{ $ca->name }}</option>
                    @endforeach
                </select>
                @error('cash_account_id')<div style="font-size:12px;color:#b91c1c;margin-top:4px;">{{ $message }}</div>@enderror
            </div>

            <div>
                <label class="form-label">Amount (GHS) <span style="color:red;">*</span></label>
                <input type="number" name="amount" value="{{ old('amount') }}" step="0.01" min="0.01" class="form-control" placeholder="0.00" required>
            </div>

            <div>
                <label class="form-label">Payment Method <span style="color:red;">*</span></label>
                <select name="payment_method" id="payment_method" class="form-control" onchange="toggleCheque(this.value)">
                    @foreach(['Cash','Cheque','Bank Transfer','Mobile Money'] as $m)
                    <option value="{{ $m }}" @selected(old('payment_method') === $m)>{{ $m }}</option>
                    @endforeach
                </select>
            </div>

            <div id="cheque-field" style="display:none;">
                <label class="form-label">Cheque Number</label>
                <input type="text" name="cheque_number" value="{{ old('cheque_number') }}" class="form-control" placeholder="Cheque no.">
            </div>

            <div style="grid-column:span 2;">
                <label class="form-label">Notes (optional)</label>
                <textarea name="notes" class="form-control" rows="2" placeholder="Any additional notes...">{{ old('notes') }}</textarea>
            </div>

        </div>
    </div>
</div>

<div style="display:flex;gap:12px;">
    <button type="submit" class="btn-primary"><i class="fas fa-save"></i> Create Voucher</button>
    <a href="{{ route('vouchers.index') }}" class="btn-outline">Cancel</a>
</div>
</form>

<script>
function toggleCheque(m) {
    document.getElementById('cheque-field').style.display = (m === 'Cheque') ? 'block' : 'none';
}
toggleCheque(document.getElementById('payment_method').value);
</script>
@include('vouchers._category_script')

@endsection