<?php

namespace Tests\Feature\Harvest;

use App\Models\Account;
use App\Models\Harvest;
use App\Models\Member;
use App\Models\Pledge;
use App\Models\PledgePayment;
use App\Models\PledgePurpose;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Pins what the Harvest page shows (every pledger's figures, their order and the four
 * top totals) so the page can change how it gets them without changing what it says.
 */
class HarvestPageFiguresTest extends TestCase
{
    use RefreshDatabase;

    private Harvest $harvest;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-16 10:00:00'));
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = User::factory()->create()->assignRole('Super Admin');
        Account::create(['code' => '4300', 'name' => 'Harvest Income', 'type' => 'Income', 'is_group' => false, 'is_active' => true, 'sort_order' => 1]);
        Account::create(['code' => '1100', 'name' => 'Cash on Hand', 'type' => 'Asset', 'is_group' => false, 'is_active' => true, 'sort_order' => 1]);
        $this->harvest = Harvest::create(['name' => 'Year End Harvest', 'year' => 2026, 'target_amount' => 20000, 'pledge_opens' => '2026-08-01', 'harvest_date' => '2026-12-12', 'status' => 'Active']);
    }

    private function pledge(string $last, float $amount, array $extra = []): Pledge
    {
        return Pledge::create($extra + [
            'member_id'         => Member::create(['first_name' => 'Test', 'last_name' => $last])->id,
            'pledge_purpose_id' => PledgePurpose::where('name', 'Harvest')->value('id'),
            'harvest_id'        => $this->harvest->id,
            'amount_pledged'    => $amount,
            'date_pledged'      => '2026-08-10',
            'status'            => 'Active',
        ]);
    }

    /** Harvest money recorded in Finance for a pledge's member: the linked payment. */
    private function financeLinked(Pledge $pledge, string $amount): void
    {
        $this->actingAs($this->admin)->post(route('finance.store'), [
            'type' => 'Harvest', 'account_id' => Account::where('code', '4300')->value('id'),
            'cash_account_id' => Account::where('code', '1100')->value('id'), 'category' => 'Income',
            'amount' => $amount, 'transaction_date' => '2026-11-15', 'payment_method' => 'Cash',
            'status' => 'Confirmed', 'harvest_id' => $this->harvest->id, 'member_id' => $pledge->member_id,
        ])->assertSessionHasNoErrors();
    }

    private function fixture(): void
    {
        $this->pledge('Zed', 1000);                                   // equal amounts, nothing paid
        $this->pledge('Adams', 1000);
        $this->pledge('Mensah', 1000)->payments()->create(['amount' => 400, 'payment_date' => '2026-11-10', 'payment_method' => 'Cash']);
        $linked = $this->pledge('Boateng', 1000);                     // paid only through Finance
        $this->financeLinked($linked, '250.00');
        $full = $this->pledge('Owusu', 2500);                         // Fulfilled
        $full->payments()->create(['amount' => 2500, 'payment_date' => '2026-11-11', 'payment_method' => 'Cash']);
        $this->pledge('Over', 300)->payments()->create(['amount' => 500, 'payment_date' => '2026-11-12', 'payment_method' => 'Cash']);   // overpaid
        Pledge::create([                                              // giver: harvest money, no pledge
            'member_id' => Member::create(['first_name' => 'Gift', 'last_name' => 'Giver'])->id,
            'pledge_purpose_id' => PledgePurpose::where('name', 'Harvest')->value('id'), 'harvest_id' => $this->harvest->id,
            'amount_pledged' => 0, 'date_pledged' => '2026-11-14', 'status' => 'Active', 'notes' => Pledge::GIVER_PREFIX . ' (no pledge)',
        ])->payments()->create(['amount' => 80, 'payment_date' => '2026-11-14', 'payment_method' => 'Cash']);
        $this->pledge('Cancelled', 900, ['status' => 'Cancelled'])->payments()->create(['amount' => 90, 'payment_date' => '2026-11-12', 'payment_method' => 'Cash']);
    }

    /** @return array{rows: array<int, array<string, string>>, stats: array<string, string>} */
    private function page(): array
    {
        $html = $this->actingAs($this->admin)->get(route('harvests.show', $this->harvest))->assertOk()->getContent();

        preg_match_all('/<div class="stat-value stat-money">(.*?)<\/div>\s*<div class="stat-label">(.*?)<\/div>/s', $html, $m, PREG_SET_ORDER);
        $stats = [];
        foreach ($m as $s) {
            $stats[trim($s[2])] = trim(html_entity_decode(strip_tags($s[1])));
        }

        preg_match_all('/<tr class="pledge-row"[^>]*>(.*?)<\/tr>/s', $html, $trs);
        $rows = [];
        foreach ($trs[1] as $tr) {
            preg_match_all('/<td[^>]*>(.*?)<\/td>/s', $tr, $td);
            $cell = fn ($i) => trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($td[1][$i]))));
            $rows[] = ['pledger' => $cell(0), 'pledged' => $cell(1), 'paid' => $cell(2), 'balance' => $cell(3), 'percent' => $cell(4), 'status' => $cell(5)];
        }

        return ['rows' => $rows, 'stats' => $stats];
    }

    public function test_the_page_shows_these_figures_for_every_pledger_and_these_four_totals(): void
    {
        $this->fixture();
        $page = $this->page();

        // Sanity: the Finance-linked payment really is on the pledge.
        $this->assertSame(250.0, (float) PledgePayment::whereHas('pledge.member', fn ($q) => $q->where('last_name', 'Boateng'))->sum('amount'));

        $byName = collect($page['rows'])->keyBy(fn ($r) => preg_replace('/ PL.*$/', '', $r['pledger']));
        $this->assertCount(7, $page['rows']);                         // the Cancelled pledge is not listed
        $this->assertArrayNotHasKey('Test Cancelled', $byName->all());

        $expect = [
            'Test Zed'     => ['1,000.00', '0.00',     '1,000.00', '0%',    'Active'],
            'Test Adams'   => ['1,000.00', '0.00',     '1,000.00', '0%',    'Active'],
            'Test Mensah'  => ['1,000.00', '400.00',   '600.00',   '40%',   'Active'],
            'Test Boateng' => ['1,000.00', '250.00',   '750.00',   '25%',   'Active'],
            'Test Owusu'   => ['2,500.00', '2,500.00', '0.00',     '100%',  'Fulfilled'],
            'Test Over'    => ['300.00',   '500.00',   '0.00',     '100%',  'Fulfilled'],
            'Gift Giver'   => ['80.00',    '80.00',    '0.00',     '100%',  'Fulfilled'],
        ];
        foreach ($expect as $name => [$pledged, $paid, $balance, $percent, $status]) {
            $row = $byName[$name] ?? $this->fail("No row for {$name}");
            $this->assertSame([$pledged, $paid, $balance, $percent, $status], [$row['pledged'], $row['paid'], $row['balance'], $row['percent'], $row['status']], $name);
        }

        $this->assertSame([
            'Target' => '20,000.00', 'Total Pledged' => '6,880.00', 'Collected' => '3,730.00', 'Outstanding' => '3,350.00',
        ], array_map(fn ($v) => trim(str_replace(['GHS', 'GH', '₵', "\u{00A0}"], '', $v)), $page['stats']));
    }

    public function test_pledgers_come_largest_pledge_first(): void
    {
        $this->fixture();
        $amounts = array_map(fn ($r) => (float) str_replace(',', '', $r['pledged']), $this->page()['rows']);

        $this->assertSame([2500.0, 1000.0, 1000.0, 1000.0, 1000.0, 300.0, 80.0], $amounts);
    }
}
