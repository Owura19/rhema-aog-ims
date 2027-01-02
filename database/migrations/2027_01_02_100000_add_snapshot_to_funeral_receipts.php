<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 4b-1: a receipt keeps what it showed (payer name, months, standing after the payment) so the printed page never
 * changes afterwards, and a receipt made by "void and record again" can point at the one it replaced. Adds two nullable
 * columns to the (so far empty) funeral_receipts table. Guarded so a half-applied run can be re-run.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('funeral_receipts', 'snapshot')) {
            Schema::table('funeral_receipts', fn (Blueprint $t) => $t->json('snapshot')->nullable());
        }
        if (! Schema::hasColumn('funeral_receipts', 'replaces_receipt_id')) {
            Schema::table('funeral_receipts', fn (Blueprint $t) => $t->unsignedBigInteger('replaces_receipt_id')->nullable()->index());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('funeral_receipts', 'replaces_receipt_id')) {
            Schema::table('funeral_receipts', function (Blueprint $t) {
                $t->dropIndex(['replaces_receipt_id']);
                $t->dropColumn('replaces_receipt_id');
            });
        }
        if (Schema::hasColumn('funeral_receipts', 'snapshot')) {
            Schema::table('funeral_receipts', fn (Blueprint $t) => $t->dropColumn('snapshot'));
        }
    }
};
