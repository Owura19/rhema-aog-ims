<?php

namespace Tests\Feature\Funeral;

use App\Models\FuneralDuesPayment;
use App\Models\FuneralEvent;
use App\Models\FuneralLevyPayment;
use App\Models\FuneralMembership;
use App\Models\Member;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Pinned first: the Giving Statement's own figures (Summary by Type, the contributions list, the Total, and the
 * Print view's totals) are identical whether or not the member has funeral records.
 */
class GivingStatementUnchangedByFuneralTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Member $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = User::factory()->create()->assignRole('Super Admin');
        $this->member = Member::create(['first_name' => 'Ama', 'last_name' => 'Test']);

        foreach ([['Tithe', '100.00', '2026-08-01'], ['Offering', '50.50', '2026-08-15'], ['Tithe', '25.25', '2026-09-01'], ['Tithe', '9.00', '2025-08-01']] as [$type, $amount, $date]) {
            Transaction::create(['type' => $type, 'category' => 'Income', 'amount' => $amount, 'transaction_date' => $date,
                'payment_method' => 'Cash', 'status' => 'Confirmed', 'member_id' => $this->member->id]);
        }
    }

    private function addFuneralData(): void
    {
        $m = FuneralMembership::create(['funeral_member_no' => 1, 'full_name' => 'Zz Test', 'member_id' => $this->member->id]);
        $e = FuneralEvent::create(['deceased_name' => 'Zz Dead', 'levy_amount' => '10.00']);
        FuneralDuesPayment::create(['funeral_membership_id' => $m->id, 'period' => '2026-01', 'amount' => '10.00', 'payment_date' => '2026-08-05']);
        FuneralLevyPayment::create(['funeral_membership_id' => $m->id, 'funeral_event_id' => $e->id, 'amount' => '10.00', 'payment_date' => '2026-08-12']);
    }

    private function figures(string $route, array $query): array
    {
        $r = $this->actingAs($this->admin)->get(route($route, ['member' => $this->member] + $query))->assertOk();

        return [
            'total' => (string) $r->viewData('total'),
            'summary' => $r->viewData('summary')->map(fn ($x) => [$x->type, (string) $x->total, (int) $x->gifts])->all(),
            'items' => $r->viewData('items')->map(fn ($x) => [$x->id, (string) $x->amount, (string) $x->type])->all(),
        ];
    }

    public function test_the_statement_and_print_figures_are_identical_with_funeral_data_present_and_absent(): void
    {
        $queries = [['from' => '2026-01-01', 'to' => '2026-12-31'], ['from' => '2026-08-01', 'to' => '2026-08-15'], ['from' => '2025-01-01', 'to' => '2026-12-31'], []];
        $run = fn () => [array_map(fn ($q) => $this->figures('member-ledger.show', $q), $queries), array_map(fn ($q) => $this->figures('member-ledger.print', $q), $queries)];

        $without = $run();
        $this->addFuneralData();
        $with = $run();

        $this->assertSame($without, $with);
        $this->assertSame('175.75', number_format((float) $without[0][0]['total'], 2, '.', ''));
    }
}
