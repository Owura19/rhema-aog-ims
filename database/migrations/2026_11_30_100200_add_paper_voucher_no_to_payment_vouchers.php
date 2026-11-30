<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The number written on the paper voucher. A new, empty column: no existing data changes. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_vouchers', function (Blueprint $table) {
            $table->string('paper_voucher_no', 30)->nullable();
        });
    }

    /** Removes the column, and the paper numbers recorded in it. */
    public function down(): void
    {
        Schema::table('payment_vouchers', function (Blueprint $table) {
            $table->dropColumn('paper_voucher_no');
        });
    }
};
