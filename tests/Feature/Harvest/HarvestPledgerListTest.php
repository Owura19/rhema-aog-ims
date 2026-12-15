<?php

namespace Tests\Feature\Harvest;

use App\Models\Harvest;
use App\Models\Member;
use App\Models\Pledge;
use App\Models\PledgePurpose;
use App\Services\Harvest\HarvestPledgerList;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HarvestPledgerListTest extends TestCase
{
    use RefreshDatabase;

    private Harvest $harvest;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->harvest = Harvest::create(['name' => 'Year End Harvest', 'year' => 2026, 'target_amount' => 9000, 'status' => 'Active']);
    }

    private function pledge(string $last, float $amount, float $paid = 0, string $status = 'Active'): Pledge
    {
        $pledge = Pledge::create([
            'member_id' => Member::create(['first_name' => 'A', 'last_name' => $last])->id,
            'pledge_purpose_id' => PledgePurpose::where('name', 'Harvest')->value('id'), 'harvest_id' => $this->harvest->id,
            'amount_pledged' => $amount, 'date_pledged' => '2026-08-10', 'status' => $status,
        ]);
        if ($paid > 0) {
            $pledge->payments()->create(['amount' => $paid, 'payment_date' => '2026-11-10', 'payment_method' => 'Cash']);
        }

        return $pledge;
    }

    public function test_equal_pledges_are_ordered_by_name_then_id_and_larger_pledges_come_first(): void
    {
        $this->pledge('Zed', 1000);
        $first  = $this->pledge('Adams', 1000);
        $second = $this->pledge('adams', 1000);   // same name, later id
        $this->pledge('Big', 5000);

        $names = HarvestPledgerList::for($this->harvest)->rows()->map(fn ($r) => $r['pledge']->id)->all();

        $this->assertSame([Pledge::where('member_id', Member::where('last_name', 'Big')->value('id'))->value('id'), $first->id, $second->id,
            Pledge::where('member_id', Member::where('last_name', 'Zed')->value('id'))->value('id')], $names);
    }

    public function test_each_row_equals_what_the_pledge_itself_reports(): void
    {
        $this->pledge('One', 1000, 400.35);
        $this->pledge('Two', 300, 500);
        $this->pledge('Three', 0.1 + 0.2, 0.1);
        $this->pledge('Four', 1234.56);

        foreach (HarvestPledgerList::for($this->harvest)->rows() as $row) {
            $pledge = Pledge::find($row['pledge']->id);
            $this->assertSame($pledge->total_paid, $row['paid']);
            $this->assertSame($pledge->balance, (float) $row['balance']);
            $this->assertEquals($pledge->progress_percent, $row['percent']);
            $this->assertSame((float) $pledge->amount_pledged, $row['pledged']);
        }
    }

    public function test_the_campaign_figures_are_the_models_and_ignore_the_search(): void
    {
        $this->pledge('Adams', 1000, 250);
        $this->pledge('Boateng', 2000);
        $this->pledge('Gone', 700, 100, 'Cancelled');

        $all  = HarvestPledgerList::for($this->harvest);
        $some = HarvestPledgerList::for($this->harvest, 'adam');

        $this->assertSame($this->harvest->total_pledged, $all->campaignTotals()['pledged']);
        $this->assertSame($this->harvest->total_paid, $all->campaignTotals()['collected']);
        $this->assertSame($this->harvest->outstanding, $all->campaignTotals()['outstanding']);
        $this->assertSame($all->campaignTotals(), $some->campaignTotals());
        $this->assertSame(['pledged' => 3000.0, 'paid' => 250.0, 'balance' => 2750.0, 'count' => 2], $all->rowTotals());
        $this->assertSame(['pledged' => 1000.0, 'paid' => 250.0, 'balance' => 750.0, 'count' => 1], $some->rowTotals());
    }

    public function test_search_matches_name_or_reference_ignoring_case_and_trims_and_limits_the_term(): void
    {
        $p = $this->pledge('Mensah', 100);
        $this->pledge('Other', 100);

        $this->assertCount(1, HarvestPledgerList::for($this->harvest, '  MENSAH ')->rows());
        $this->assertCount(1, HarvestPledgerList::for($this->harvest, strtolower($p->reference))->rows());
        $this->assertCount(2, HarvestPledgerList::for($this->harvest, '   ')->rows());
        $this->assertCount(0, HarvestPledgerList::for($this->harvest, 'nobody')->rows());
        $this->assertSame(100, mb_strlen(HarvestPledgerList::cleanTerm(str_repeat('x', 300))));
    }
}
