<?php

use App\Models\Account;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Accounts the weekly financial report needs: the receipt lines that had no account,
 * and Bank Charges.
 *
 * Only adds. An account whose code (fixed codes) or name under that parent (next-free
 * codes) already exists is skipped, so running it twice creates nothing new. Does
 * nothing for a parent that isn't there (an empty chart on a fresh install).
 */
return new class extends Migration
{
    /** Parent code => [code => name]. */
    private const FIXED = [
        '4400' => [
            '4409' => 'House of Praise A/G',
            '4410' => 'Maranatha A/G',
            '4411' => 'Exchange of Pulpit',
            '4412' => 'Donation Received',
            '4413' => 'Unknown Mobile Money',
        ],
    ];

    /** [parent code, name]: each takes the next free code after the parent's accounts. */
    private const NEXT_FREE = [
        ['4700', 'Seed Sowing'],
        ['5300', 'Bank Charges'],
    ];

    public function up(): void
    {
        DB::transaction(function () {
            foreach (self::FIXED as $parentCode => $accounts) {
                if (! $parent = Account::where('code', $parentCode)->first()) {
                    continue;
                }

                foreach ($accounts as $code => $name) {
                    if (! Account::where('code', $code)->exists()) {
                        $this->add($parent, (string) $code, $name);
                    }
                }
            }

            foreach (self::NEXT_FREE as [$parentCode, $name]) {
                $parent = Account::where('code', $parentCode)->first();
                if ($parent && ! Account::where('parent_id', $parent->id)->where('name', $name)->exists()) {
                    $this->add($parent, $this->nextFreeCode($parent), $name);
                }
            }
        });
    }

    /**
     * The accounts stay on rollback: money may have been posted to them, and an account
     * that was skipped because it already existed must not be removed.
     */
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
