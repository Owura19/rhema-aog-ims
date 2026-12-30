<?php

namespace Tests\Feature\Funeral;

use App\Models\FuneralDuesPayment;
use App\Models\FuneralEvent;
use App\Models\FuneralLevyPayment;
use App\Models\FuneralMembership;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class FuneralTablesTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_tables_exist(): void
    {
        foreach (['funeral_memberships', 'funeral_events', 'funeral_dues_payments', 'funeral_levy_payments', 'funeral_import_map', 'funeral_changes', 'funeral_import_runs'] as $t) {
            $this->assertTrue(Schema::hasTable($t), $t);
        }
    }

    public function test_a_membership_can_sit_in_the_holding_area_with_payments(): void
    {
        $m = FuneralMembership::create(['funeral_member_no' => 1, 'full_name' => 'Test Person']);
        $e = FuneralEvent::create(['deceased_name' => 'Test Deceased', 'levy_amount' => '10.00']);
        FuneralDuesPayment::create(['funeral_membership_id' => $m->id, 'period' => '2026-01', 'amount' => '10.00', 'payment_date' => '2026-02-01']);
        FuneralLevyPayment::create(['funeral_membership_id' => $m->id, 'funeral_event_id' => $e->id, 'amount' => '10.00', 'payment_date' => '2026-04-19']);

        $this->assertNull($m->fresh()->member_id);
        $this->assertSame('10.00', $m->duesPayments()->first()->amount);
        $this->assertSame(1, $e->levyPayments()->count());
    }

    /**
     * Collections stage 1 made this a plain index so a voided levy cannot block its replacement.
     * "One live levy per event and member" is enforced by the screens built in a later stage.
     */
    public function test_levy_lookup_by_event_and_membership_is_indexed_but_no_longer_unique(): void
    {
        $this->assertTrue(Schema::hasIndex('funeral_levy_payments', 'funeral_levy_event_member_index'));
        $this->assertFalse(Schema::hasIndex('funeral_levy_payments', 'funeral_levy_event_member_unique'));
    }

    public function test_funeral_member_no_is_unique(): void
    {
        FuneralMembership::create(['funeral_member_no' => 1, 'full_name' => 'A']);

        $this->expectException(QueryException::class);
        FuneralMembership::create(['funeral_member_no' => 1, 'full_name' => 'B']);
    }
}
