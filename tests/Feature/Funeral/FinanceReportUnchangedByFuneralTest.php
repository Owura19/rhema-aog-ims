<?php

namespace Tests\Feature\Funeral;

use App\Models\FuneralDuesPayment;
use App\Models\FuneralEvent;
use App\Models\FuneralLevyPayment;
use App\Models\FuneralMembership;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Pinned first: the Finance Report's own figures must be identical whether or not funeral records exist.
 * The funeral card is extra; it never feeds, or is fed by, the Finance totals.
 */
class FinanceReportUnchangedByFuneralTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = User::factory()->create()->assignRole('Super Admin');

        foreach ([
            ['Tithe', 'Income', '100.00', '2026-08-01'], ['Offering', 'Income', '50.50', '2026-08-15'],
            ['Expense', 'Expense', '30.25', '2026-08-31'], ['Tithe', 'Income', '200.00', '2026-09-01'],
            ['Tithe', 'Income', '5.00', '2025-08-10'],
        ] as [$type, $category, $amount, $date]) {
            Transaction::create(['type' => $type, 'category' => $category, 'amount' => $amount, 'transaction_date' => $date, 'payment_method' => 'Cash', 'status' => 'Confirmed']);
        }
    }

    private function addFuneralData(): void
    {
        $m = FuneralMembership::create(['funeral_member_no' => 1, 'full_name' => 'Zz Test']);
        $e = FuneralEvent::create(['deceased_name' => 'Zz Dead', 'levy_amount' => '10.00']);
        foreach (['2026-08-02', '2026-08-20', '2026-09-05', '2025-08-10'] as $i => $date) {
            FuneralDuesPayment::create(['funeral_membership_id' => $m->id, 'period' => '2026-0'.($i + 1), 'amount' => '10.00', 'payment_date' => $date]);
        }
        FuneralLevyPayment::create(['funeral_membership_id' => $m->id, 'funeral_event_id' => $e->id, 'amount' => '10.00', 'payment_date' => '2026-08-12']);
    }

    /** What the page computes for Finance, nothing about funeral. */
    private function figures(array $query): array
    {
        $r = $this->actingAs($this->admin)->get(route('finance.report', $query))->assertOk();

        return [
            'income' => (string) $r->viewData('income'), 'expense' => (string) $r->viewData('expense'), 'balance' => (string) $r->viewData('balance'),
            'byType' => $r->viewData('byType')->map(fn ($x) => [$x->category, $x->type, (string) $x->total, (int) $x->count])->all(),
            'months' => $r->viewData('monthRows'),
            'givers' => $r->viewData('topGivers')->map(fn ($x) => [$x->member_id, (string) $x->total])->all(),
        ];
    }

    public function test_the_finance_report_totals_are_identical_with_funeral_data_present_and_absent(): void
    {
        $queries = [['year' => 2026], ['year' => 2026, 'month' => 8], ['year' => 2025], ['date_from' => '2026-08-01', 'date_to' => '2026-08-31'], ['date_from' => '2026-08-10']];

        $without = array_map(fn ($q) => $this->figures($q), $queries);
        $this->addFuneralData();
        $with = array_map(fn ($q) => $this->figures($q), $queries);

        $this->assertSame($without, $with);
        $this->assertSame('150.50', number_format((float) $without[1]['income'], 2, '.', ''));
        $this->assertSame('30.25', number_format((float) $without[1]['expense'], 2, '.', ''));
    }

    public function test_funeral_data_creates_no_finance_rows(): void
    {
        $before = Transaction::count();

        $this->addFuneralData();

        $this->assertSame($before, Transaction::count());
    }
}
