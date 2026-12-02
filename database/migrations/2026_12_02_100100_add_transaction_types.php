<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Five more transaction types. The new values go at the end of the enum, so existing rows
 * are untouched; "First Fruit" stays for the records that have it.
 */
return new class extends Migration
{
    public function up(): void
    {
        // ENUM / MODIFY syntax is MySQL-specific; this app runs on MySQL only.
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        DB::statement("ALTER TABLE `transactions` MODIFY `type` ENUM('Tithe','Offering','Project Offering','Harvest','First Fruit','Seed','Pledge','Donation','Expense','Other',"
            . "'Revival/Retreat/Seminar','Departments','Unknown MOMO','Fund Raising','All Night') NOT NULL");
    }

    /** Left in place: transactions may be using the new types. */
    public function down(): void
    {
    }
};
