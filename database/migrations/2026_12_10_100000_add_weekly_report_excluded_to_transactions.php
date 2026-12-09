<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A payment the Weekly Report lists but does not count in its totals.
 *
 * The flag is read by the Weekly Report only: the transaction, its voucher, its ledger entry
 * and every other report are untouched. There is no screen for it yet. For now it is set for
 * one payment, the cheque for voucher PV-00253 (TXN-01534), which Finance asked to leave out
 * of the week of 1 to 7 December 2026. A database without that reference (a fresh or test
 * one) is left as it is, and running this twice changes nothing more.
 */
return new class extends Migration
{
    private const REFERENCE = 'TXN-01534';

    public function up(): void
    {
        if (! Schema::hasColumn('transactions', 'weekly_report_excluded')) {
            Schema::table('transactions', function (Blueprint $table) {
                $table->boolean('weekly_report_excluded')->default(false)->after('status');
            });
        }

        DB::table('transactions')->where('reference', self::REFERENCE)->update(['weekly_report_excluded' => true]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('transactions', 'weekly_report_excluded')) {
            Schema::table('transactions', function (Blueprint $table) {
                $table->dropColumn('weekly_report_excluded');
            });
        }
    }
};
