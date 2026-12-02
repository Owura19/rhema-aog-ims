<?php

use App\Models\Account;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Six expense accounts for payment vouchers: three under 5100 "Department Expenses", three
 * under 5200 "Administration Expenses". The weekly report lists them by these names.
 *
 * Only adds. A name that already exists under its parent is skipped, so running it twice
 * creates nothing new. Does nothing for a parent that isn't there (an empty chart on a
 * fresh install, which the seeder fills).
 */
return new class extends Migration
{
    /** [parent code, name]: each takes the next free code after the parent's accounts. */
    private const ACCOUNTS = [
        ['5100', "Christ Ambassadors (CA's)"],
        ['5100', 'Youth Ministry'],
        ['5100', 'Joy Fellowship'],
        ['5200', 'Atonsu District / Ash East / AG Ghana'],
        ['5200', 'Meetings'],
        ['5200', 'Official Entertainment'],
    ];

    public function up(): void
    {
        DB::transaction(function () {
            foreach (self::ACCOUNTS as [$parentCode, $name]) {
                $parent = Account::where('code', $parentCode)->first();
                if ($parent && ! Account::where('parent_id', $parent->id)->where('name', $name)->exists()) {
                    $this->add($parent, $this->nextFreeCode($parent), $name);
                }
            }
        });
    }

    /** The accounts stay on rollback: money may have been charged to them. */
    public function down(): void
    {
    }

    /** Same type as the parent, listed after its last sibling. */
    private function add(Account $parent, string $code, string $name): void
    {
        $lastSort = Account::where('parent_id', $parent->id)->max('sort_order') ?? $parent->sort_order;

        Account::create([
            'code'       => $code,
            'name'       => $name,
            'type'       => $parent->type,
            'parent_id'  => $parent->id,
            'is_group'   => false,
            'is_active'  => true,
            'sort_order' => $lastSort + 1,
        ]);
    }

    /** The first unused code above the parent's highest account in its own hundred. */
    private function nextFreeCode(Account $parent): string
    {
        $base = (int) $parent->code;

        $code = Account::where('parent_id', $parent->id)->pluck('code')
            ->map(fn ($c) => (int) $c)
            ->filter(fn ($c) => $c > $base && $c < $base + 100)
            ->push($base)
            ->max() + 1;

        while (Account::where('code', (string) $code)->exists()) {
            $code++;
        }

        return (string) $code;
    }
};
