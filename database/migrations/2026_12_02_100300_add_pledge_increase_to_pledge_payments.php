<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pledge_payments', function (Blueprint $table) {
            // How much of the pledge's amount_pledged is there because of this payment
            // (an overpayment the recorder accepted). Null: it raised nothing.
            $table->decimal('pledge_increase', 12, 2)->nullable()->after('amount');
        });
    }

    public function down(): void
    {
        Schema::table('pledge_payments', function (Blueprint $table) {
            $table->dropColumn('pledge_increase');
        });
    }
};
