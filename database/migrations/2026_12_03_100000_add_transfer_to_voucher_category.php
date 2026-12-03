<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Adds 'Transfer' (money moved between the church's own cash and bank accounts) to the
 * payment voucher categories. No rows are changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE `payment_vouchers` MODIFY `category` ENUM('Expense','Asset','Transfer') NOT NULL");
    }

    public function down(): void
    {
        $transfers = DB::table('payment_vouchers')->where('category', 'Transfer')->count();

        if ($transfers > 0) {
            throw new RuntimeException("Cannot roll back: {$transfers} Bank Transfer voucher(s) exist. "
                . 'Delete them on the Payment Vouchers page first (which also removes their ledger entries).');
        }

        DB::statement("ALTER TABLE `payment_vouchers` MODIFY `category` ENUM('Expense','Asset') NOT NULL");
    }
};
