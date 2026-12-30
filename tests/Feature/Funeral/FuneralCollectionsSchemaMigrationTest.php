<?php

namespace Tests\Feature\Funeral;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * Stage 1 of funeral collections: the schema migration run over a database that already holds
 * imported-style history. Nothing that exists may change, up or down.
 *
 * ALTER TABLE ends a MySQL transaction, so rows written here are not rolled back by RefreshDatabase:
 * every test removes its own rows and leaves the schema fully migrated (see wipe()).
 */
class FuneralCollectionsSchemaMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const OLD_TABLES = ['funeral_memberships', 'funeral_events', 'funeral_dues_payments', 'funeral_levy_payments', 'funeral_changes'];

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_30_110000_add_funeral_collections_schema.php');
    }

    /** Child tables first, so foreign keys never block it. */
    private function wipe(): void
    {
        foreach (['funeral_levy_liabilities', 'funeral_levy_payments', 'funeral_dues_payments', 'funeral_changes', 'funeral_import_map', 'funeral_events', 'funeral_memberships', 'funeral_receipts'] as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->delete();
            }
        }
    }

    private function insertRows(string $table, array $rows): void
    {
        foreach ($rows as $row) {
            DB::table($table)->insert($row);
        }
    }

    /** Imported-style rows, written with the OLD columns only (the schema is rolled back first). */
    private function insertImportedHistory(): void
    {
        $at = ['created_at' => '2026-12-20 10:00:00', 'updated_at' => '2026-12-20 10:00:00'];
        $this->insertRows('funeral_memberships', [
            ['id' => 101, 'funeral_member_no' => 7, 'member_id' => null, 'full_name' => 'Zz Holding', 'phone' => '0240000001', 'enrolled_date' => '2022-03-01', 'monthly_dues_amount' => '10.00', 'enrollment_status' => 'ACTIVE', 'is_active' => 1, 'dues_start' => '2022-03', 'import_batch' => 2] + $at,
            ['id' => 102, 'funeral_member_no' => 8, 'member_id' => 55, 'linked_at' => '2026-12-21 09:00:00', 'linked_by' => 3, 'full_name' => 'Zz Linked', 'is_active' => 0, 'withdrawal_date' => '2025-06-30', 'withdrawal_reason' => 'Moved away', 'notes' => 'kept', 'import_batch' => 1] + $at,
        ]);
        $this->insertRows('funeral_events', [
            ['id' => 201, 'deceased_name' => 'Zz Late One', 'date_of_death' => null, 'date_recorded' => '2026-08-10', 'levy_amount' => '10.00', 'notes' => 'n1'] + $at,
            ['id' => 202, 'deceased_name' => 'Zz Late Two', 'date_recorded' => '2026-09-01', 'levy_amount' => '15.00'] + $at,
        ]);
        $this->insertRows('funeral_dues_payments', [
            ['id' => 301, 'funeral_membership_id' => 102, 'period' => '2026-01', 'amount' => '10.00', 'payment_date' => '2026-08-02', 'payment_method' => 'CASH', 'payment_number' => 'P-1', 'receipt_number' => 'OLD-1', 'status' => 'COMPLETED'] + $at,
            ['id' => 302, 'funeral_membership_id' => 102, 'period' => '2026-01', 'amount' => '10.00', 'payment_date' => '2026-08-02', 'status' => 'VOID', 'void_reason' => 'Entered twice', 'voided_at' => '2026-08-03 08:00:00', 'notes' => 'dup'] + $at,
            ['id' => 303, 'funeral_membership_id' => 101, 'period' => '2024-02', 'amount' => '5.50', 'payment_date' => '2025-03-01', 'payment_method' => 'MOBILE_MONEY'] + $at,
        ]);
        $this->insertRows('funeral_levy_payments', [
            ['id' => 401, 'funeral_membership_id' => 102, 'funeral_event_id' => 201, 'amount' => '10.00', 'payment_date' => '2026-08-12', 'payment_method' => 'CASH', 'receipt_number' => 'OLD-L1', 'status' => 'COMPLETED'] + $at,
            ['id' => 402, 'funeral_membership_id' => 102, 'funeral_event_id' => 202, 'amount' => '15.00', 'payment_date' => '2026-09-01'] + $at,
            ['id' => 403, 'funeral_membership_id' => 101, 'funeral_event_id' => 201, 'amount' => '10.00', 'payment_date' => '2026-08-15', 'status' => 'VOID'] + $at,
        ]);
        $this->insertRows('funeral_changes', [
            ['id' => 501, 'funeral_membership_id' => 102, 'member_id' => 55, 'user_id' => 3, 'user_name' => 'Zz Admin', 'source' => 'link', 'field' => 'funeral_membership', 'old_value' => null, 'new_value' => 'Linked', 'created_at' => '2026-12-21 09:00:00'],
        ]);
    }

    /** Every row of the old tables, by table. */
    private function snapshot(): array
    {
        $out = [];
        foreach (self::OLD_TABLES as $table) {
            $out[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        }

        return $out;
    }

    /** The old columns of a snapshot row only. */
    private function onlyOld(array $rows, array $oldKeys): array
    {
        return array_map(fn ($r) => array_intersect_key($r, array_flip($oldKeys)), $rows);
    }

    public function test_up_adds_only_and_every_existing_row_keeps_every_value_and_becomes_imported(): void
    {
        $m = $this->migration();
        try {
            $m->down();
            $this->insertImportedHistory();
            $before = $this->snapshot();

            $m->up();
            $after = $this->snapshot();

            foreach (self::OLD_TABLES as $table) {
                $oldKeys = array_keys($before[$table][0]);
                $this->assertSame($before[$table], $this->onlyOld($after[$table], $oldKeys), "{$table}: an existing value changed");
                $this->assertCount(count($before[$table]), $after[$table], "{$table}: row count changed");
            }

            foreach (['funeral_dues_payments', 'funeral_levy_payments', 'funeral_events'] as $table) {
                $this->assertSame(0, DB::table($table)->where('origin', '!=', 'imported')->count(), $table);
                $this->assertSame(DB::table($table)->count(), DB::table($table)->where('origin', 'imported')->count(), $table);
            }
            $this->assertSame(2, DB::table('funeral_events')->where('status', 'ACTIVE')->count());
            foreach (['funeral_dues_payments', 'funeral_levy_payments'] as $table) {
                $this->assertSame(0, DB::table($table)->where(fn ($q) => $q->whereNotNull('funeral_receipt_id')->orWhereNotNull('recorded_by')->orWhereNotNull('voided_by'))->count(), $table);
            }
            $this->assertSame(0, DB::table('funeral_levy_payments')->whereNotNull('void_reason')->count());
            $this->assertSame(0, DB::table('funeral_memberships')->whereNotNull('withdrawn_by')->count());
            $this->assertSame(0, DB::table('funeral_changes')->where(fn ($q) => $q->whereNotNull('funeral_event_id')->orWhereNotNull('funeral_receipt_id'))->count());
        } finally {
            $this->wipe();
            $m->up();
        }
    }

    public function test_the_new_tables_start_empty_except_the_two_seeded_rates(): void
    {
        $this->assertSame(0, DB::table('funeral_receipts')->count());
        $this->assertSame(0, DB::table('funeral_levy_liabilities')->count());
        $this->assertSame(
            [['effective_from' => '2000-01', 'amount' => '5.00'], ['effective_from' => '2024-01', 'amount' => '10.00']],
            DB::table('funeral_dues_rates')->orderBy('effective_from')->get(['effective_from', 'amount'])->map(fn ($r) => (array) $r)->all(),
        );
    }

    public function test_running_up_again_is_safe_and_adds_nothing(): void
    {
        $this->migration()->up();

        $this->assertSame(2, DB::table('funeral_dues_rates')->count());
        $this->assertTrue(Schema::hasIndex('funeral_levy_payments', 'funeral_levy_event_member_index'));
        $this->assertFalse(Schema::hasIndex('funeral_levy_payments', 'funeral_levy_event_member_unique'));
    }

    public function test_the_levy_index_change_keeps_the_event_lookup_indexed_and_allows_a_replacement_row(): void
    {
        $this->assertTrue(Schema::hasIndex('funeral_levy_payments', ['funeral_event_id', 'funeral_membership_id']));
        try {
            $this->insertImportedHistoryForLevyReplacement();
            $this->assertSame(2, DB::table('funeral_levy_payments')->where('funeral_event_id', 201)->where('funeral_membership_id', 102)->count());
        } finally {
            $this->wipe();
        }
    }

    private function insertImportedHistoryForLevyReplacement(): void
    {
        $at = ['created_at' => now(), 'updated_at' => now()];
        DB::table('funeral_memberships')->insert(['id' => 102, 'funeral_member_no' => 8, 'full_name' => 'Zz Linked'] + $at);
        DB::table('funeral_events')->insert(['id' => 201, 'deceased_name' => 'Zz Late', 'levy_amount' => '10.00'] + $at);
        $levy = ['funeral_membership_id' => 102, 'funeral_event_id' => 201, 'amount' => '10.00', 'payment_date' => '2026-08-12'] + $at;
        DB::table('funeral_levy_payments')->insert([['status' => 'VOID'] + $levy, ['status' => 'COMPLETED'] + $levy]);
    }

    public function test_down_restores_the_old_shape_and_every_old_value_is_still_there(): void
    {
        $m = $this->migration();
        try {
            $m->down();
            $this->insertImportedHistory();
            $before = $this->snapshot();
            $m->up();
            $m->down();

            $this->assertSame($before, $this->snapshot());
            foreach (['funeral_dues_rates', 'funeral_receipts', 'funeral_levy_liabilities'] as $table) {
                $this->assertFalse(Schema::hasTable($table), $table);
            }
            $this->assertFalse(Schema::hasColumn('funeral_dues_payments', 'origin'));
            $this->assertFalse(Schema::hasColumn('funeral_levy_payments', 'void_reason'));
            $this->assertFalse(Schema::hasColumn('funeral_events', 'status'));
            $this->assertFalse(Schema::hasColumn('funeral_memberships', 'withdrawn_by'));
            $this->assertFalse(Schema::hasColumn('funeral_changes', 'funeral_event_id'));
            $this->assertTrue(Schema::hasIndex('funeral_levy_payments', 'funeral_levy_event_member_unique'));
            $this->assertFalse(Schema::hasIndex('funeral_levy_payments', 'funeral_levy_event_member_index'));
        } finally {
            $this->wipe();
            $m->up();
        }
        $this->assertTrue(Schema::hasTable('funeral_receipts'));
    }

    public function test_down_refuses_and_changes_nothing_when_a_recorded_payment_exists(): void
    {
        $m = $this->migration();
        try {
            DB::table('funeral_memberships')->insert(['id' => 102, 'funeral_member_no' => 8, 'full_name' => 'Zz Linked', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('funeral_dues_payments')->insert(['funeral_membership_id' => 102, 'period' => '2027-01', 'amount' => '10.00', 'payment_date' => '2027-01-05', 'origin' => 'recorded', 'created_at' => now(), 'updated_at' => now()]);

            try {
                $m->down();
                $this->fail('down() should refuse');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('recorded by the collections screens', $e->getMessage());
            }

            $this->assertTrue(Schema::hasColumn('funeral_dues_payments', 'origin'));
            $this->assertSame(1, DB::table('funeral_dues_payments')->where('origin', 'recorded')->count());
        } finally {
            $this->wipe();
        }
    }

    public function test_down_refuses_when_an_audit_row_belongs_to_an_event(): void
    {
        $m = $this->migration();
        try {
            DB::table('funeral_changes')->insert(['funeral_membership_id' => null, 'funeral_event_id' => 9, 'source' => 'event', 'field' => 'raised', 'created_at' => now()]);

            $this->expectException(RuntimeException::class);
            $m->down();
        } finally {
            $this->wipe();
        }
    }

    public function test_an_audit_row_may_now_belong_to_an_event_or_a_receipt_instead_of_a_membership(): void
    {
        try {
            DB::table('funeral_changes')->insert(['funeral_membership_id' => null, 'funeral_event_id' => 9, 'funeral_receipt_id' => 4, 'source' => 'event', 'field' => 'raised', 'created_at' => now()]);

            $this->assertSame(1, DB::table('funeral_changes')->whereNull('funeral_membership_id')->count());
        } finally {
            $this->wipe();
        }
    }
}
