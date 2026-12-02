{{--
    Paying more than a pledge's balance: a notice and the "Accept pledge increase" box, which
    must be ticked before the form saves. Include inside the form, after its amount field.
    $increaseFor: the pledge's figures (pledged, paid, current = this payment's present amount),
    or nothing when the harvest picker supplies them through window.pledgeIncrease().
    The server enforces the same rule (HarvestLinker::checkIncrease).
--}}
<div id="pledge-increase" role="alert" data-pledge="{{ json_encode($increaseFor ?? null) }}"
     style="margin-bottom:20px; padding:14px 18px; background:#fffbeb; border:1px solid #fde68a; border-radius:8px; color:#92400e; font-size:14px; {{ $errors->has('accept_increase') ? '' : 'display:none;' }}">
    <div id="pledge-increase-text" style="margin-bottom:8px;">@error('accept_increase'){{ $message }}@enderror</div>
    <label style="display:flex; gap:8px; align-items:center; font-weight:600;">
        <input type="checkbox" name="accept_increase" id="accept-increase" value="1" {{ old('accept_increase') ? 'checked' : '' }}>
        Accept pledge increase
    </label>
</div>

<script>
(function () {
    const box    = document.getElementById('pledge-increase');
    const note   = document.getElementById('pledge-increase-text');
    const accept = document.getElementById('accept-increase');
    const form   = box.closest('form');
    const amount = form.querySelector('[name="amount"]');
    const status = form.querySelector('select[name="status"]');
    let pledge = JSON.parse(box.dataset.pledge || 'null');
    let shown  = null;   // what the notice last said: a different figure must be accepted afresh

    const cents = n => Math.round(Number(n || 0) * 100);
    const money = c => 'GHS ' + (c / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

    function update() {
        const value = cents(amount.value);
        let over = 0, to = 0;
        if (pledge && (!status || status.value === 'Confirmed')) {
            const current = cents(pledge.current);
            const others  = cents(pledge.paid) - current;
            over = value > current ? value - Math.max(0, cents(pledge.pledged) - others) : 0;
            to = others + value;
        }
        const applies = over > 0;
        box.style.display = applies ? '' : 'none';
        accept.required = applies;
        if (!applies) { accept.checked = false; shown = null; return; }
        const text = 'This is ' + money(over) + ' more than the pledge balance. Saving will raise this pledge from '
            + money(cents(pledge.pledged)) + ' to ' + money(to) + '.';
        if (shown !== null && shown !== text) accept.checked = false;
        note.textContent = shown = text;
    }

    // Only the harvest picker feeds figures in; fixed figures from the page are never replaced
    window.pledgeIncrease = pledge ? null : p => { pledge = p; update(); };
    amount.addEventListener('input', update);
    status && status.addEventListener('change', update);
    if (pledge) update();
})();
</script>
