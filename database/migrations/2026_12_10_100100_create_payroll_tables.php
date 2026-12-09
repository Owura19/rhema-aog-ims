<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Staff payroll. Kept entirely apart from the finance ledger: nothing here references transactions,
 * journal entries or accounts. Money is decimal(12,2); percentages are decimal(7,4) (5.5000 = 5.5%).
 * Bank account, SSNIT and TIN numbers are written through the `encrypted` cast, so those columns hold
 * ciphertext (text) and need APP_KEY to be read.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_staff', function (Blueprint $table) {
            $table->id();
            $table->string('full_name');
            $table->string('job_title');
            $table->string('category', 40);                    // Pastors | Office and admin staff | Other church workers
            $table->decimal('basic_salary', 12, 2);
            $table->string('bank_name');
            $table->text('bank_account_no');                   // encrypted
            $table->text('ssnit_no')->nullable();              // encrypted
            $table->text('tin')->nullable();                   // encrypted
            $table->boolean('is_active')->default(true);
            $table->date('start_date');
            $table->date('end_date')->nullable();              // last month paid is the month of this date
            $table->timestamps();
        });

        // Rates in force from a date (the latest row on or before the run month applies).
        Schema::create('payroll_rate_sets', function (Blueprint $table) {
            $table->id();
            $table->date('effective_from')->unique();
            $table->decimal('ssnit_employee_pct', 7, 4);
            $table->decimal('ssnit_employer_pct', 7, 4);
            $table->decimal('tier1_pct', 7, 4);
            $table->decimal('tier2_pct', 7, 4);
            $table->decimal('ssnit_min_insurable', 12, 2)->nullable();   // empty = no floor
            $table->decimal('ssnit_max_insurable', 12, 2)->nullable();   // empty = no cap
            $table->string('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // Monthly PAYE bands in force from a date: a set of bands, each a width and a rate.
        Schema::create('payroll_tax_band_sets', function (Blueprint $table) {
            $table->id();
            $table->date('effective_from')->unique();
            $table->string('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('payroll_tax_bands', function (Blueprint $table) {
            $table->id();
            $table->foreignId('band_set_id')->constrained('payroll_tax_band_sets')->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->decimal('band_width', 12, 2)->nullable();   // null = the last, open-ended band
            $table->decimal('rate_pct', 7, 4);
            $table->unique(['band_set_id', 'position']);
        });

        Schema::create('payroll_settings', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->string('value');
            $table->timestamps();
        });

        Schema::create('payroll_runs', function (Blueprint $table) {
            $table->id();
            $table->char('period', 7)->unique();                // YYYY-MM
            $table->string('status', 12)->default('draft');    // draft | finalised
            $table->json('rates_snapshot')->nullable();         // the rates and bands used, kept at finalise
            $table->decimal('total_basic', 14, 2)->default(0);
            $table->decimal('total_ssnit_employee', 14, 2)->default(0);
            $table->decimal('total_ssnit_employer', 14, 2)->default(0);
            $table->decimal('total_paye', 14, 2)->default(0);
            $table->decimal('total_net', 14, 2)->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('finalised_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('finalised_at')->nullable();
            $table->timestamps();
        });

        Schema::create('payroll_run_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('run_id')->constrained('payroll_runs')->cascadeOnDelete();
            $table->foreignId('payroll_staff_id')->constrained('payroll_staff')->restrictOnDelete();
            // The person's details as they were for this run: later edits to the staff record never change it.
            $table->string('full_name');
            $table->string('job_title');
            $table->string('category', 40);
            $table->string('bank_name');
            $table->text('bank_account_no');                    // encrypted
            $table->text('ssnit_no')->nullable();               // encrypted
            $table->text('tin')->nullable();                    // encrypted
            $table->decimal('basic', 12, 2);
            $table->decimal('ssnit_base', 12, 2)->default(0);
            $table->decimal('ssnit_employee', 12, 2)->default(0);
            $table->decimal('ssnit_employer', 12, 2)->default(0);
            $table->decimal('tier1', 12, 2)->default(0);
            $table->decimal('tier2', 12, 2)->default(0);
            $table->decimal('taxable', 12, 2)->default(0);
            $table->decimal('paye', 12, 2)->default(0);
            $table->decimal('net', 12, 2)->default(0);
            $table->timestamp('excluded_at')->nullable();       // left out of this (draft) run, with a note
            $table->string('excluded_note')->nullable();
            $table->timestamps();
            $table->unique(['run_id', 'payroll_staff_id']);
        });

        Schema::create('payroll_run_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('run_id')->constrained('payroll_runs')->cascadeOnDelete();
            $table->string('action', 20);                       // created | regenerated | excluded | included | finalised | reopened
            $table->foreignId('payroll_staff_id')->nullable()->constrained('payroll_staff')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('note', 500)->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        foreach (['payroll_run_events', 'payroll_run_lines', 'payroll_runs', 'payroll_settings', 'payroll_tax_bands',
                  'payroll_tax_band_sets', 'payroll_rate_sets', 'payroll_staff'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
