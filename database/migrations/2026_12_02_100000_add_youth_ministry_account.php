<?php

use App\Models\Account;
use Illuminate\Database\Migrations\Migration;

/**
 * Income account 4414 "Youth Ministry" under 4400 "Department Fund (Ministry)".
 *
 * Only adds: does nothing when the code already exists, or when there is no 4400 (an empty
 * chart on a fresh install, which the seeder fills).
 */
return new class extends Migration
{
    public function up(): void
    {
        $parent = Account::where('code', '4400')->first();
        if (! $parent || Account::where('code', '4414')->exists()) {
            return;
        }

        Account::create([
            'code'       => '4414',
            'name'       => 'Youth Ministry',
            'type'       => 'Income',
            'parent_id'  => $parent->id,
            'is_group'   => false,
            'is_active'  => true,
            'sort_order' => (Account::where('parent_id', $parent->id)->max('sort_order') ?? $parent->sort_order) + 1,
        ]);
    }

    /** The account stays on rollback: money may have been posted to it. */
    public function down(): void
    {
    }
};
