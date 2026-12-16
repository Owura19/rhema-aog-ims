<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One receipt for several payments recorded together. Each payment stays an ordinary row in
 * transactions, tied to its receipt by the receipt_number it already has a column for.
 * Additive only: nothing existing is changed or filled in.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_receipts', function (Blueprint $table) {
            $table->id();
            // RCT-00001, taken from the id, so it is written straight after the insert
            $table->string('number', 20)->nullable()->unique();
            // one-time token of the form that made it: the same submit twice is one receipt
            $table->uuid('form_token')->unique();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('transactions', function (Blueprint $table) {
            $table->index('receipt_number', 'transactions_receipt_number_index');
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropIndex('transactions_receipt_number_index');
        });

        Schema::dropIfExists('payment_receipts');
    }
};
