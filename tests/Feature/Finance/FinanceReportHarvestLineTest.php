<?php

namespace Tests\Feature\Finance;

use App\Models\Account;
use App\Models\Pledge;
use App\Models\PledgePayment;
use App\Models\PledgePurpose;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Finance Report, Breakdown by Type: one Harvest line (Harvest + every Pledge-type transaction). */
class FinanceReportHarvestLineTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Account $harvestProceeds;
    private Account $otherIncome;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = User::factory()->create()->assignRole('Super Admin');

        $this->harvestProceeds = $this->account('4300', 'Harvest Proceeds');
        $this->otherIncome = $this->account('4700', 'Other Income');
        $this->account('5100', 'Welfare', 'Expense');

        $harvestPledge = $this->pledge('Harvest');
        $harvest2026Pledge = $this->pledge('Harvest 2026');
        $buildingPledge = $this->pledge('Building Fund');

        $this->tx('Harvest', '100.00', '2026-08-05');                 // Harvest-type
        $this->tx('Harvest', '50.00', '2026-08-20');
        $this->payment($harvestPledge, '30.00', '2026-08-06');         // Pledge-type, harvest pledge
        $this->payment($harvest2026Pledge, '7.00', '2026-08-07');      // purpose named "Harvest 2026"
        $this->payment($buildingPledge, '20.00', '2026-08-07');        // Pledge-type, Building Fund: also Harvest
        $this->tx('Pledge', '5.00', '2026-08-08', 'Confirmed', $this->harvestProceeds);   // no link, on 4300
        $this->tx('Pledge', '3.00', '2026-08-09', 'Confirmed', $this->otherIncome);       // no link, other account: also Harvest
        $this->payment($buildingPledge, '2.00', '2026-08-10', $this->harvestProceeds);    // Building Fund, posted to 4300
        $this->payment($buildingPledge, '10.00', '2026-09-03');
        $this->tx('Expense', '40.00', '2026-08-11', 'Confirmed', $this->account('5100', 'Welfare', 'Expense'), 'Expense');
        $this->tx('Harvest', '999.00', '2026-08-12', 'Pending');       // not Confirmed: never counted
    }

    private function account(string $code, string $name, string $type = 'Income'): Account
    {
        return Account::firstOrCreate(['code' => $code], [
            'name' => $name, 'type' => $type, 'is_group' => false, 'is_active' => true, 'sort_order' => (int) $code,
        ]);
    }

    private function pledge(string $purpose): Pledge
    {
        return Pledge::create([
            'pledge_purpose_id' => PledgePurpose::firstOrCreate(['name' => $purpose], ['is_active' => true])->id,
            'pledger_name' => 'Someone', 'amount_pledged' => 1000, 'date_pledged' => '2026-01-01', 'status' => 'Active',
        ]);
    }

    private function tx(string $type, string $amount, string $date, string $status = 'Confirmed', ?Account $account = null, string $category = 'Income'): Transaction
    {
        return Transaction::create([
            'type' => $type, 'category' => $category, 'amount' => $amount, 'transaction_date' => $date,
            'payment_method' => 'Cash', 'status' => $status, 'account_id' => $account?->id,
        ]);
    }

    /** A Pledge-type transaction that is the payment of the pledge (the link the report follows). */
    private function payment(Pledge $pledge, string $amount, string $date, ?Account $account = null): void
    {
        $tx = $this->tx('Pledge', $amount, $date, 'Confirmed', $account ?? $this->otherIncome);
        PledgePayment::create([
            'pledge_id' => $pledge->id, 'amount' => $amount, 'payment_date' => $date,
            'payment_method' => 'Cash', 'transaction_id' => $tx->id,
        ]);
    }

    private function page(array $query = ['year' => 2026]): TestResponse
    {
        return $this->actingAs($this->admin)->get(route('finance.report', $query))->assertOk();
    }

    /** @return array<string, array{count: int, total: float}> "Category Type" => count and total */
    private function lines(TestResponse $response): array
    {
        return $response->viewData('byType')
            ->mapWithKeys(fn ($r) => [$r->category . ' ' . $r->type => ['count' => (int) $r->count, 'total' => (float) $r->total]])
            ->all();
    }

    private function incomeLinesTotal(array $lines): float
    {
        return array_sum(array_map(fn ($k, $v) => str_starts_with($k, 'Income ') ? $v['total'] : 0, array_keys($lines), $lines));
    }

    public function test_harvest_is_one_line_with_every_pledge_type_transaction(): void
    {
        $lines = $this->lines($this->page(['year' => 2026, 'month' => 8]));

        // Harvest type 100 + 50; Pledge type 30 + 7 + 20 + 5 + 3 + 2, whatever the purpose or account
        $this->assertSame(['count' => 8, 'total' => 217.0], $lines['Income Harvest']);
        $this->assertArrayNotHasKey('Income Pledge', $lines);
        $this->assertSame(['count' => 1, 'total' => 40.0], $lines['Expense Expense']);
    }

    public function test_other_types_keep_their_own_line(): void
    {
        $this->tx('Tithe', '11.00', '2026-08-13', 'Confirmed', $this->harvestProceeds);

        $lines = $this->lines($this->page(['year' => 2026, 'month' => 8]));

        $this->assertSame(['count' => 1, 'total' => 11.0], $lines['Income Tithe']);
        $this->assertSame(['count' => 8, 'total' => 217.0], $lines['Income Harvest']);
    }

    public function test_the_lines_add_up_to_the_cards_and_the_cards_are_unchanged(): void
    {
        $response = $this->page(['year' => 2026, 'month' => 8]);
        $lines = $this->lines($response);

        $this->assertSame(217.0, $this->incomeLinesTotal($lines));
        $this->assertSame(217.0, (float) $response->viewData('income'));
        $this->assertSame(40.0, (float) $response->viewData('expense'));
        $this->assertSame(177.0, (float) $response->viewData('balance'));

        // what the cards were before: every Confirmed transaction of the month, summed on its own
        $raw = Transaction::where('status', 'Confirmed')->whereMonth('transaction_date', 8)->where('category', 'Income')->sum('amount');
        $this->assertSame((float) $raw, (float) $response->viewData('income'));
        $this->assertSame(array_sum(array_column($lines, 'count')), Transaction::where('status', 'Confirmed')->whereMonth('transaction_date', 8)->count());
    }

    public function test_the_whole_year(): void
    {
        $response = $this->page(['year' => 2026]);
        $lines = $this->lines($response);

        $this->assertSame(['count' => 9, 'total' => 227.0], $lines['Income Harvest']);   // the 10 in September too
        $this->assertArrayNotHasKey('Income Pledge', $lines);
        $this->assertSame(227.0, $this->incomeLinesTotal($lines));
        $this->assertSame(227.0, (float) $response->viewData('income'));
        $this->assertSame(187.0, (float) $response->viewData('balance'));
    }

    public function test_a_date_range_gives_the_same_split_and_totals(): void
    {
        $response = $this->page(['date_from' => '2026-08-06', 'date_to' => '2026-08-08']);
        $lines = $this->lines($response);

        // 30 (6 Aug) + 7 and the Building Fund 20 (7 Aug) + 5 (8 Aug)
        $this->assertSame(['count' => 4, 'total' => 62.0], $lines['Income Harvest']);
        $this->assertArrayNotHasKey('Income Pledge', $lines);
        $this->assertSame(62.0, (float) $response->viewData('income'));
        $this->assertSame(62.0, $this->incomeLinesTotal($lines));

        $from = $this->lines($this->page(['date_from' => '2026-09-01']));
        $this->assertSame(['count' => 1, 'total' => 10.0], $from['Income Harvest']);   // a Building Fund payment
        $this->assertArrayNotHasKey('Income Pledge', $from);
    }

    public function test_the_page_shows_one_harvest_line_and_no_pledge_line(): void
    {
        $html = $this->page(['year' => 2026, 'month' => 8])->getContent();

        $this->assertStringContainsString('GHS 217.00', $html);
        $this->assertDoesNotMatchRegularExpression('~<td style="font-weight:600;">\s*Pledge\s*</td>~', $html);
        $this->assertMatchesRegularExpression('~<td style="font-weight:600;">\s*Harvest\s*</td>~', $html);
    }

    public function test_it_changes_no_data(): void
    {
        $before = Transaction::orderBy('id')->get()->toJson();
        $writes = [];
        \DB::listen(function ($query) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete|alter|drop|create|truncate)\b/i', $query->sql) && ! str_contains($query->sql, '`sessions`')) {
                $writes[] = $query->sql;
            }
        });

        $this->page(['year' => 2026]);

        $this->assertSame([], $writes);
        $this->assertSame($before, Transaction::orderBy('id')->get()->toJson());
    }
}
