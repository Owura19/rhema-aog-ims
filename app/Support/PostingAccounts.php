<?php

namespace App\Support;

use App\Models\Account;
use Illuminate\Support\Collection;

/** Which accounts "Post to Account" offers for a transaction type (config/finance_types.php). */
class PostingAccounts
{
    /** The types offered; a record's own type is added when it is no longer one of them. */
    public static function types(?string $current = null): array
    {
        $types = config('finance_types.types');

        return $current && ! in_array($current, $types, true) ? [...$types, $current] : $types;
    }

    /** @return ?list<int> the account ids the type may post to; null when it is not limited */
    public static function idsFor(?string $type): ?array
    {
        if (in_array($type, config('finance_types.any_expense_account'), true)) {
            $query = Account::where('type', 'Expense')->where('is_group', false);
        } elseif ($codes = config('finance_types.accounts')[$type] ?? null) {
            $query = Account::whereIn('code', $codes);
        } else {
            return null;
        }

        return $query->where('is_active', true)->orderBy('sort_order')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return array<string, list<int>> type => account ids, for the limited types */
    public static function map(): array
    {
        return collect(config('finance_types.types'))->mapWithKeys(fn ($type) => [$type => self::idsFor($type)])
            ->reject(fn ($ids) => $ids === null)->all();
    }

    /**
     * The accounts for the dropdown's script and first rendering: those under a heading
     * first, heading by heading, then the rest, as the list has always been laid out.
     *
     * @return list<array{id: int, label: string, group: ?string, type: string}>
     */
    public static function options(Collection $accounts): array
    {
        \Illuminate\Database\Eloquent\Collection::make($accounts)->loadMissing('parent');
        $row = fn (Account $a) => ['id' => (int) $a->id, 'label' => "{$a->code} — {$a->name}", 'group' => $a->parent?->name, 'type' => $a->type];

        return $accounts->whereNotNull('parent_id')->groupBy('parent_id')->flatten(1)
            ->concat($accounts->whereNull('parent_id'))
            ->map($row)->values()->all();
    }

    /**
     * What the dropdown holds to begin with.
     *
     * @param  array  $options  from options(): every income and expense account
     * @param  array  $balance  from options(): the asset and liability accounts on offer
     * @param  ?int   $current  the record's own account, always kept (edit page)
     * @return list<array>
     */
    public static function choices(array $options, array $balance, ?string $type, string $category, ?int $current = null): array
    {
        if (! $type) {
            return [];
        }

        if (in_array($category, ['Asset', 'Liability'], true)) {
            return array_values(array_filter($balance, fn ($a) => $a['type'] === $category));
        }

        $ids = self::idsFor($type);
        $list = array_filter($options, fn ($a) => $ids === null || in_array($a['id'], $ids, true) || $a['id'] === $current);

        // A record on an asset or liability account keeps it, and may move within that kind.
        $own = collect($balance)->firstWhere('id', $current);

        return array_values([...$list, ...($own ? array_filter($balance, fn ($a) => $a['type'] === $own['type']) : [])]);
    }
}
