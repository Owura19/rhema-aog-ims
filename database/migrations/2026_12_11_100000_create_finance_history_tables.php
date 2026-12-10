<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Figures from before the ledger began (the Jan to Jun 2026 workbook), kept as history for the
 * monthly Income & Expenditure report. They never create transactions, journal entries, loan
 * repayments or balances: these two tables are all an import writes to.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('finance_history_imports')) {
            Schema::create('finance_history_imports', function (Blueprint $table) {
                $table->id();
                $table->string('label');
                $table->string('source')->nullable();             // where the figures came from, e.g. "Half-year workbook Jan–Jun 2026"
                $table->string('file_name')->nullable();
                $table->char('file_sha256', 64)->nullable();
                $table->unsignedInteger('row_count')->default(0);
                $table->unsignedBigInteger('income_pesewas')->default(0);
                $table->unsignedBigInteger('expense_pesewas')->default(0);
                $table->string('status', 20)->default('active')->index();   // active | superseded
                $table->foreignId('imported_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('imported_at')->nullable();
                $table->timestamp('superseded_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('finance_history_lines')) {
            Schema::create('finance_history_lines', function (Blueprint $table) {
                $table->id();
                $table->foreignId('import_id')->constrained('finance_history_imports')->restrictOnDelete();
                $table->unsignedSmallInteger('year');
                $table->unsignedTinyInteger('month');
                $table->string('section', 10);                    // income | expense
                $table->string('ref', 4);                         // A1..A6, B1..B5
                $table->string('line');                           // the workbook's line name
                $table->string('sub_line', 150)->default('');     // '' for the line itself
                $table->unsignedBigInteger('amount_pesewas');
                $table->string('source')->nullable();
                $table->timestamps();

                $table->unique(['import_id', 'year', 'month', 'section', 'ref', 'sub_line'], 'history_line_unique');
                $table->index(['year', 'month']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('finance_history_lines');
        Schema::dropIfExists('finance_history_imports');
    }
};
