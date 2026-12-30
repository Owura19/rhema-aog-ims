<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The funeral board's records, kept standalone: nothing here touches the ledger, transactions,
 * pledges or SMS. New tables only; no existing table is altered. Money is decimal(10,2).
 * funeral_memberships.member_id is null while the person is in the "not yet linked" holding area.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('funeral_memberships', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('funeral_member_no')->unique();
            $table->unsignedBigInteger('member_id')->nullable()->index();   // no FK: history outlives the member
            $table->timestamp('linked_at')->nullable();
            $table->unsignedBigInteger('linked_by')->nullable();
            $table->string('full_name');
            $table->string('phone', 30)->nullable();
            $table->date('enrolled_date')->nullable();
            $table->decimal('monthly_dues_amount', 10, 2)->default(0);
            $table->string('enrollment_status', 20)->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('dues_start', 7)->nullable();   // YYYY-MM
            $table->date('withdrawal_date')->nullable();
            $table->string('withdrawal_reason')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedTinyInteger('import_batch')->nullable();
            $table->timestamps();
        });

        Schema::create('funeral_events', function (Blueprint $table) {
            $table->id();
            $table->string('deceased_name');
            $table->date('date_of_death')->nullable();
            $table->date('date_recorded')->nullable();
            $table->decimal('levy_amount', 10, 2)->default(0);
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('funeral_dues_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('funeral_membership_id')->constrained('funeral_memberships');
            $table->string('period', 7);   // YYYY-MM; not unique, the source is trusted as exported
            $table->decimal('amount', 10, 2);
            $table->date('payment_date');
            $table->string('payment_method', 20)->default('CASH');
            $table->string('payment_number', 40)->nullable();
            $table->string('receipt_number', 40)->nullable();
            $table->string('status', 20)->default('COMPLETED');
            $table->string('void_reason')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['funeral_membership_id', 'period']);
        });

        Schema::create('funeral_levy_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('funeral_membership_id')->constrained('funeral_memberships');
            $table->foreignId('funeral_event_id')->constrained('funeral_events');
            $table->decimal('amount', 10, 2);
            $table->date('payment_date');
            $table->string('payment_method', 20)->default('CASH');
            $table->string('receipt_number', 40)->nullable();
            $table->string('status', 20)->default('COMPLETED');
            $table->timestamps();
            $table->unique(['funeral_event_id', 'funeral_membership_id'], 'funeral_levy_event_member_unique');
        });

        Schema::create('funeral_import_map', function (Blueprint $table) {
            $table->id();
            $table->string('source_table', 40);
            $table->string('source_id', 64);
            $table->string('local_table', 40);
            $table->unsignedBigInteger('local_id');
            $table->string('source_hash', 64)->nullable();   // to report a source row that later changed
            $table->timestamps();
            $table->unique(['source_table', 'source_id']);
        });

        Schema::create('funeral_changes', function (Blueprint $table) {
            $table->id();
            // No foreign keys: the history outlives whatever it points at.
            $table->unsignedBigInteger('funeral_membership_id')->index();
            $table->unsignedBigInteger('member_id')->nullable()->index();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('user_name')->nullable();
            $table->string('source', 20);   // import | link | unlink | edit
            $table->string('field', 40);
            $table->text('old_value')->nullable();
            $table->text('new_value')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('funeral_import_runs', function (Blueprint $table) {
            $table->id();
            $table->string('batch', 20);
            $table->boolean('dry_run')->default(false);
            $table->string('status', 20);   // ok | failed
            $table->json('totals')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
        });
    }

    public function down(): void
    {
        foreach (['funeral_import_runs', 'funeral_changes', 'funeral_import_map', 'funeral_levy_payments', 'funeral_dues_payments', 'funeral_events', 'funeral_memberships'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
