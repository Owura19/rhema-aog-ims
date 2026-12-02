{{--
    "Post to Account": offers only the accounts of the chosen transaction type.
    Expects $options and $balance (PostingAccounts::options), $type, $category, $selected and
    $current (the record's own account on the edit page, always kept; otherwise null).
    On the create page, Asset and Liability categories list the accounts of that kind.
--}}
@php
    $typeAccounts = \App\Support\PostingAccounts::map();
    $choices = \App\Support\PostingAccounts::choices($options, $balance, $type, $category, $current);
    // a type with only one account has it chosen already (not on the edit page's first view)
    if (! $selected && ! $current && count($choices) === 1 && count($typeAccounts[$type] ?? []) === 1) {
        $selected = $choices[0]['id'];
    }
    $groupOf = fn (array $a) => in_array($a['type'], ['Asset', 'Liability'], true)
        ? (in_array($category, ['Asset', 'Liability'], true) ? null : $a['type'] . ' accounts')
        : $a['group'];
@endphp
<select name="account_id" id="account_id" class="form-control {{ $errors->has('account_id') ? 'is-invalid' : '' }}">
    <option value="">{{ $type ? 'Select account' : 'Choose a transaction type first' }}</option>
    @foreach(collect($choices)->chunkWhile(fn ($a, $key, $chunk) => $groupOf($a) === $groupOf($chunk->last())) as $chunk)
        @php($label = $groupOf($chunk->first()))
        @if($label)<optgroup label="{{ $label }}">@endif
        @foreach($chunk as $a)
            <option value="{{ $a['id'] }}" {{ (string) $selected === (string) $a['id'] ? 'selected' : '' }}>{{ $a['label'] }}{{ in_array($category, ['Asset', 'Liability'], true) ? ' (' . $a['type'] . ')' : '' }}</option>
        @endforeach
        @if($label)</optgroup>@endif
    @endforeach
</select>

<script>
(function () {
    const select  = document.getElementById('account_id');
    const options = @json($options);
    const balance = @json($balance);
    const byType  = @json((object) $typeAccounts);
    const current = @json($current);

    // The page's own type and category fields are further down or up: read them when needed.
    window.fillPostingAccounts = function () {
        const type     = document.querySelector('select[name="type"]').value;
        const category = document.querySelector('select[name="category"]').value;
        const onSheet  = category === 'Asset' || category === 'Liability';
        const ids      = Object.prototype.hasOwnProperty.call(byType, type) ? byType[type] : null;
        const own      = balance.find(a => a.id === current);

        let list = [];
        if (type && onSheet) {
            list = balance.filter(a => a.type === category)
                .map(a => ({ id: a.id, label: a.label + ' (' + a.type + ')', group: null }));
        } else if (type) {
            list = options.filter(a => ids === null || ids.includes(a.id) || a.id === current);
            if (own) {
                list = list.concat(balance.filter(a => a.type === own.type)
                    .map(a => ({ id: a.id, label: a.label, group: a.type + ' accounts' })));
            }
        }

        select.innerHTML = '';
        select.add(new Option(type ? 'Select account' : 'Choose a transaction type first', ''));
        let group = null;
        let holder = select;
        list.forEach(a => {
            if (a.group !== group) {
                group = a.group;
                holder = select;
                if (group) {
                    holder = document.createElement('optgroup');
                    holder.label = group;
                    select.appendChild(holder);
                }
            }
            holder.appendChild(new Option(a.label, a.id));
        });

        // Changing the type clears the choice, unless the type has just one account.
        select.value = (!onSheet && ids !== null && ids.length === 1) ? String(ids[0]) : '';
    };
})();
</script>
