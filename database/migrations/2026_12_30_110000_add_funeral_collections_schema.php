<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 1 of funeral collections: the schema only. No screen and no behaviour changes.
 *
 * The funeral_* tables are LIVE with imported history, so this migration only ADDS: three new
 * tables and new nullable / defaulted columns. No existing row is rewritten. Every existing dues
 * payment, levy payment and event becomes origin = 'imported' through the column default.
 * The two index changes are described where they happen.
 *
 * Guarded with hasTable / hasColumn / hasIndex, so a half-applied run can be re-run.
 * down() restores the old shape. It refuses (and changes nothing) when rows made by the new
 * features would be lost or would break the old constraints.
 */
return new class extends Migration
{
    private const LEVY_UNIQUE = 'funeral_levy_event_member_unique';

    private const LEVY_INDEX = 'funeral_levy_event_member_index';

    public function up(): void
    {
        $this->newTables();
        $this->seedRates();

        // origin: 'imported' for everything that exists now (and everything funeral:import writes);
        // 'recorded' is written only by the collections screens built later.
        $this->addColumns('funeral_dues_payments', function (Blueprint $t) {
            $t->string('origin', 10)->default('imported')->after('status');
            $t->unsignedBigInteger('funeral_receipt_id')->nullable()->index();
            $t->unsignedBigInteger('recorded_by')->nullable();
            $t->unsignedBigInteger('voided_by')->nullable();
        }, 'origin');

        $this->addColumns('funeral_levy_payments', function (Blueprint $t) {
            $t->string('origin', 10)->default('imported')->after('status');
            $t->unsignedBigInteger('funeral_receipt_id')->nullable()->index();
            $t->unsignedBigInteger('recorded_by')->nullable();
            $t->unsignedBigInteger('voided_by')->nullable();
            $t->string('void_reason')->nullable();
            $t->timestamp('voided_at')->nullable();
            $t->text('notes')->nullable();
        }, 'origin');

        $this->addColumns('funeral_events', function (Blueprint $t) {
            $t->string('origin', 10)->default('imported')->after('notes');
            $t->string('status', 20)->default('ACTIVE')->after('origin');
            $t->unsignedBigInteger('raised_by')->nullable();
        }, 'origin');

        $this->addColumns('funeral_memberships', function (Blueprint $t) {
            $t->unsignedBigInteger('withdrawn_by')->nullable();
        }, 'withdrawn_by');

        // funeral_changes: a death event or a receipt belongs to no single membership.
        if (! Schema::hasColumn('funeral_changes', 'funeral_event_id')) {
            Schema::table('funeral_changes', function (Blueprint $t) {
                $t->unsignedBigInteger('funeral_event_id')->nullable()->index();
                $t->unsignedBigInteger('funeral_receipt_id')->nullable()->index();
            });
        }
        // Existing rows keep their value; only the NOT NULL rule is lifted.
        Schema::table('funeral_changes', function (Blueprint $t) {
            $t->unsignedBigInteger('funeral_membership_id')->nullable()->change();
        });

        // Levy uniqueness: a voided levy must not block the one that replaces it, so the unique index
        // becomes a plain one and the screens (later) enforce "one live levy per event and member".
        // The plain index goes in FIRST: the event foreign key needs an index that starts with it.
        if (! Schema::hasIndex('funeral_levy_payments', self::LEVY_INDEX)) {
            Schema::table('funeral_levy_payments', fn (Blueprint $t) => $t->index(['funeral_event_id', 'funeral_membership_id'], self::LEVY_INDEX));
        }
        if (Schema::hasIndex('funeral_levy_payments', self::LEVY_UNIQUE)) {
            Schema::table('funeral_levy_payments', fn (Blueprint $t) => $t->dropUnique(self::LEVY_UNIQUE));
        }
    }

    public function down(): void
    {
        // Refuse rather than lose or break anything.
        if (Schema::hasColumn('funeral_changes', 'funeral_event_id')
            && DB::table('funeral_changes')->where(fn ($q) => $q->whereNull('funeral_membership_id')->orWhereNotNull('funeral_event_id')->orWhereNotNull('funeral_receipt_id'))->exists()) {
            throw new RuntimeException('Cannot roll back: funeral_changes holds rows about events or receipts.');
        }
        if (Schema::hasColumn('funeral_levy_payments', 'origin')
            && DB::table('funeral_levy_payments')->select('funeral_event_id', 'funeral_membership_id')
                ->groupBy('funeral_event_id', 'funeral_membership_id')->havingRaw('COUNT(*) > 1')->get()->isNotEmpty()) {
            throw new RuntimeException('Cannot roll back: two levy rows share an event and a membership, so the unique index cannot return.');
        }
        foreach (['funeral_dues_payments', 'funeral_levy_payments', 'funeral_events'] as $table) {
            if (Schema::hasColumn($table, 'origin') && DB::table($table)->where('origin', '!=', 'imported')->exists()) {
                throw new RuntimeException("Cannot roll back: {$table} holds rows recorded by the collections screens.");
            }
        }

        if (! Schema::hasIndex('funeral_levy_payments', self::LEVY_UNIQUE)) {
            Schema::table('funeral_levy_payments', fn (Blueprint $t) => $t->unique(['funeral_event_id', 'funeral_membership_id'], self::LEVY_UNIQUE));
        }
        if (Schema::hasIndex('funeral_levy_payments', self::LEVY_INDEX)) {
            Schema::table('funeral_levy_payments', fn (Blueprint $t) => $t->dropIndex(self::LEVY_INDEX));
        }

        Schema::table('funeral_changes', function (Blueprint $t) {
            $t->unsignedBigInteger('funeral_membership_id')->nullable(false)->change();
        });
        if (Schema::hasColumn('funeral_changes', 'funeral_event_id')) {
            Schema::table('funeral_changes', fn (Blueprint $t) => $t->dropColumn(['funeral_event_id', 'funeral_receipt_id']));
        }

        $this->dropColumns('funeral_memberships', ['withdrawn_by']);
        $this->dropColumns('funeral_events', ['origin', 'status', 'raised_by']);
        $this->dropColumns('funeral_levy_payments', ['origin', 'funeral_receipt_id', 'recorded_by', 'voided_by', 'void_reason', 'voided_at', 'notes']);
        $this->dropColumns('funeral_dues_payments', ['origin', 'funeral_receipt_id', 'recorded_by', 'voided_by']);

        foreach (['funeral_levy_liabilities', 'funeral_receipts', 'funeral_dues_rates'] as $table) {
            Schema::dropIfExists($table);
        }
    }

    private function newTables(): void
    {
        if (! Schema::hasTable('funeral_dues_rates')) {
            Schema::create('funeral_dues_rates', function (Blueprint $t) {
                $t->id();
                $t->string('effective_from', 7)->unique();   // YYYY-MM: the rate applies from this month on
                $t->decimal('amount', 10, 2);
                $t->unsignedBigInteger('created_by')->nullable();
                $t->timestamps();
            });
        }

        if (! Schema::hasTable('funeral_receipts')) {
            Schema::create('funeral_receipts', function (Blueprint $t) {
                $t->id();
                $t->string('number', 40)->nullable()->unique();      // FRC-00001, written once the id is known
                $t->string('form_token', 64)->nullable()->unique();  // a double click makes one receipt
                $t->unsignedBigInteger('payer_membership_id')->nullable()->index();
                $t->date('payment_date');
                $t->string('payment_method', 20);                    // CASH | MOBILE_MONEY | BANK_TRANSFER
                $t->decimal('total', 10, 2)->default(0);
                $t->string('status', 20)->default('COMPLETED');
                $t->string('void_reason')->nullable();
                $t->unsignedBigInteger('voided_by')->nullable();
                $t->timestamp('voided_at')->nullable();
                $t->unsignedBigInteger('sms_log_id')->nullable();
                $t->text('notes')->nullable();
                $t->unsignedBigInteger('created_by')->nullable();
                $t->timestamps();
            });
        }

        if (! Schema::hasTable('funeral_levy_liabilities')) {
            Schema::create('funeral_levy_liabilities', function (Blueprint $t) {
                $t->id();
                $t->foreignId('funeral_event_id')->constrained('funeral_events');
                $t->foreignId('funeral_membership_id')->constrained('funeral_memberships');
                $t->decimal('amount_due', 10, 2);
                $t->string('source', 20)->default('raised');         // raised (new death) | backfill (imported event)
                $t->unsignedBigInteger('created_by')->nullable();
                $t->timestamps();
                $t->unique(['funeral_event_id', 'funeral_membership_id'], 'funeral_liability_event_member_unique');
            });
        }
    }

    /** GHS 5 before Jan 2024 and GHS 10 from Jan 2024. Written only into the new, empty table. */
    private function seedRates(): void
    {
        foreach (['2000-01' => '5.00', '2024-01' => '10.00'] as $from => $amount) {
            if (! DB::table('funeral_dues_rates')->where('effective_from', $from)->exists()) {
                DB::table('funeral_dues_rates')->insert(['effective_from' => $from, 'amount' => $amount, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    private function addColumns(string $table, callable $columns, string $marker): void
    {
        if (! Schema::hasColumn($table, $marker)) {
            Schema::table($table, $columns);
        }
    }

    private function dropColumns(string $table, array $columns): void
    {
        $present = array_values(array_filter($columns, fn ($c) => Schema::hasColumn($table, $c)));
        if ($present) {
            Schema::table($table, function (Blueprint $t) use ($present, $table) {
                foreach ($present as $c) {
                    if ($c === 'funeral_receipt_id') {
                        $t->dropIndex($table.'_funeral_receipt_id_index');
                    }
                }
                $t->dropColumn($present);
            });
        }
    }
};
