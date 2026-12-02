<?php

namespace Tests\Feature\Harvest;

use App\Models\Harvest;
use App\Models\Member;
use App\Models\Pledge;
use App\Models\PledgePurpose;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Outstanding totals add up each pledge's own balance: a surplus never pays someone else's debt. */
class PledgeOutstandingTest extends TestCase
{
    use RefreshDatabase;

    private Harvest $harvest;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->actingAs(User::factory()->create()->assignRole('Super Admin'));
        $this->harvest = Harvest::create(['name' => 'Year End Harvest', 'year' => 2026, 'target_amount' => 20000, 'status' => 'Active']);

        // One pledge overpaid by 5,000 and one with nothing paid
        $this->pledge(5000)->payments()->create(['amount' => 10000, 'payment_date' => '2026-11-10', 'payment_method' => 'Cash']);
        $this->pledge(5000);
        // Cancelled pledges stay out
        $this->pledge(700, 'Cancelled');
    }

    private function pledge(float $amount, string $status = 'Active'): Pledge
    {
        return Pledge::create([
            'member_id' => Member::create(['first_name' => 'Test', 'last_name' => 'Member'])->id,
            'pledge_purpose_id' => PledgePurpose::where('name', 'Harvest')->value('id'), 'harvest_id' => $this->harvest->id,
            'amount_pledged' => $amount, 'date_pledged' => '2026-08-10', 'status' => $status,
        ]);
    }

    public function test_the_harvest_page_the_pledge_list_and_the_summary_by_service_show_what_is_still_owed(): void
    {
        $this->assertSame(5000.0, $this->harvest->fresh()->outstanding);
        $this->assertSame(5000.0, $this->get(route('harvests.show', $this->harvest))->assertOk()->viewData('harvest')->outstanding);
        $this->assertSame(5000.0, $this->get(route('pledges.index'))->assertOk()->viewData('summary')['outstanding']);

        $summary = $this->get(route('pledges.summary'))->assertOk();
        $this->assertSame(5000.0, $summary->viewData('grand')->outstanding);
        $this->assertSame([5000.0], $summary->viewData('rows')->pluck('outstanding')->all());

        // The report already added up balance by balance: they now agree
        $this->assertSame(5000.0, (float) $this->get(route('pledges.report'))->viewData('totals')['outstanding']);
    }
}
