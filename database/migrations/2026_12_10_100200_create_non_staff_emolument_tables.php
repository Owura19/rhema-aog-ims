<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Non-staff emoluments: fixed monthly allowances paid in full (no tax, no deductions) to people who
 * need not be church members. Own tables, nothing posts to the finance ledger. Account numbers are
 * encrypted (text columns) like the staff payroll ones.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('non_staff_recipients', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('role_description');
            $table->string('bank_name');
            $table->text('bank_account_no');                   // encrypted
            $table->decimal('monthly_allowance', 12, 2);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('non_staff_runs', function (Blueprint $table) {
            $table->id();
            $table->char('period', 7)->unique();               // YYYY-MM
            $table->string('status', 12)->default('draft');    // draft | finalised
            $table->decimal('total', 14, 2)->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('finalised_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('finalised_at')->nullable();
            $table->timestamps();
        });

        Schema::create('non_staff_run_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('run_id')->constrained('non_staff_runs')->cascadeOnDelete();
            $table->foreignId('recipient_id')->constrained('non_staff_recipients')->restrictOnDelete();
            $table->string('name');
            $table->string('role_description');
            $table->string('bank_name');
            $table->text('bank_account_no');                   // encrypted
            $table->decimal('amount', 12, 2);
            $table->timestamp('excluded_at')->nullable();
            $table->string('excluded_note')->nullable();
            $table->timestamps();
            $table->unique(['run_id', 'recipient_id']);
        });

        Schema::create('non_staff_run_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('run_id')->constrained('non_staff_runs')->cascadeOnDelete();
            $table->string('action', 20);                      // created | regenerated | excluded | included | finalised | reopened
            $table->foreignId('recipient_id')->nullable()->constrained('non_staff_recipients')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('note', 500)->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        foreach (['non_staff_run_events', 'non_staff_run_lines', 'non_staff_runs', 'non_staff_recipients'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
