{{--
    What the Category changes on the create and edit forms. An account option may carry
    data-type (create form: Expense or Asset), data-cash (a cash or bank account, which an
    Asset cannot be charged to) and data-transfer (one a Bank Transfer may use).
--}}
<script>
function applyCategory() {
    const cat = document.getElementById('category').value;
    const transfer = cat === 'Transfer';
    const to = document.getElementById('account_id');
    const from = document.getElementById('cash_account_id');

    const offer = (select, allowed) => {
        Array.from(select.options).forEach(o => {
            if (!o.value) return;
            o.hidden = o.disabled = !allowed(o);
        });
        const chosen = select.options[select.selectedIndex];
        if (chosen && chosen.disabled) select.value = '';
    };
    offer(to, o => transfer ? 'transfer' in o.dataset
        : (!o.dataset.type || o.dataset.type === cat) && !(cat === 'Asset' && 'cash' in o.dataset));
    offer(from, o => !transfer || 'transfer' in o.dataset);

    const label = (id, whenTransfer) => {
        const el = document.getElementById(id);
        el.dataset.normal = el.dataset.normal || el.textContent;
        el.textContent = transfer ? whenTransfer : el.dataset.normal;
    };
    label('payee-label', 'Person handling the money');
    label('account-label', 'To account');
    label('cash-label', 'From account');
    const payee = document.getElementById('payee');   // the create form's placeholder
    if (payee) payee.placeholder = transfer ? 'Who is carrying or depositing it' : 'Who is being paid';

    // From comes before To for a transfer.
    const account = document.getElementById('account-field');
    const cash = document.getElementById('cash-field');
    account.parentNode.insertBefore(transfer ? cash : account, transfer ? account : cash);

    checkAccounts();
}
function checkAccounts() {
    const to = document.getElementById('account_id');
    const same = document.getElementById('category').value === 'Transfer'
        && to.value !== '' && to.value === document.getElementById('cash_account_id').value;
    to.setCustomValidity(same ? 'The From and To accounts must be different.' : '');
    document.getElementById('same-account').style.display = same ? 'block' : 'none';
}
document.getElementById('category').addEventListener('change', applyCategory);
document.getElementById('account_id').addEventListener('change', checkAccounts);
document.getElementById('cash_account_id').addEventListener('change', checkAccounts);
applyCategory();
</script>
