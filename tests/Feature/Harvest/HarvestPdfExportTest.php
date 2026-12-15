<?php

namespace Tests\Feature\Harvest;

use App\Models\Harvest;
use App\Models\JournalEntry;
use App\Models\Member;
use App\Models\Pledge;
use App\Models\PledgePayment;
use App\Models\PledgePurpose;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Harvest\HarvestPledgerList;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HarvestPdfExportTest extends TestCase
{
    use RefreshDatabase;

    private Harvest $harvest;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->harvest = Harvest::create(['name' => '2026 End of Year Harvest', 'year' => 2026, 'target_amount' => 20000, 'harvest_date' => '2026-12-12', 'status' => 'Active']);
    }

    private function as(string $role): static
    {
        return $this->actingAs(User::factory()->create()->assignRole($role));
    }

    private function pledge(string $first, string $last, float $amount, float $paid = 0): Pledge
    {
        $pledge = Pledge::create([
            'member_id' => Member::create(['first_name' => $first, 'last_name' => $last, 'phone' => '0244000111', 'email' => strtolower($first . $last) . '-secret@example.test'])->id,
            'pledge_purpose_id' => PledgePurpose::where('name', 'Harvest')->value('id'), 'harvest_id' => $this->harvest->id,
            'amount_pledged' => $amount, 'date_pledged' => '2026-08-10', 'status' => 'Active', 'notes' => 'PRIVATE-NOTE',
        ]);
        if ($paid > 0) {
            $pledge->payments()->create(['amount' => $paid, 'payment_date' => '2026-11-10', 'payment_method' => 'Cash']);
        }

        return $pledge;
    }

    /** The PDF's own page, as HTML: what the PDF is made from. */
    private function html(?string $q = null): string
    {
        $list = HarvestPledgerList::for($this->harvest, $q);

        return view('harvests.pdf.pledgers', [
            'harvest' => $this->harvest, 'list' => $list, 'campaign' => $list->campaignTotals(), 'totals' => $list->rowTotals(),
            'churchName' => 'Rhema', 'generatedAt' => 'now',
        ])->render();
    }

    public function test_the_download_is_a_landscape_a4_pdf_with_a_safe_file_name(): void
    {
        $this->pledge('Kofi', 'Mensah', 1000, 400);
        $this->as('Super Admin');

        $response = $this->get(route('harvests.export.pdf', $this->harvest))->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('content-type'));
        $this->assertMatchesRegularExpression('/filename=Harvest-Pledgers-2026-end-of-year-harvest-\d{8}\.pdf/', $response->headers->get('content-disposition'));
        $this->assertStringStartsWith('%PDF', $response->getContent());
        $this->assertMatchesRegularExpression('/MediaBox\s*\[\s*0(\.0+)?\s+0(\.0+)?\s+841\.89\d*\s+595\.28\d*\s*\]/', $response->getContent());

        $this->assertMatchesRegularExpression('/-filtered\.pdf/', $this->get(route('harvests.export.pdf', ['harvest' => $this->harvest, 'q' => 'kofi']))->headers->get('content-disposition'));
    }

    public function test_the_page_shows_the_header_the_four_totals_the_rows_and_a_totals_row(): void
    {
        $this->pledge('Kofi', 'Mensah', 1000, 400);
        $this->pledge('Ama', 'Boateng', 2500, 2500);
        $this->pledge('Yaw', 'Over', 300, 500);
        $html = $this->html();

        foreach (['2026 End of Year Harvest — Pledgers', 'Dec 12, 2026', 'Target', 'Total Pledged', 'Collected', 'Outstanding',
            'GHS 20,000.00', 'GHS 3,800.00', 'GHS 3,400.00', 'GHS 600.00', 'Kofi Mensah', 'Ama Boateng', 'Yaw Over', 'TOTAL (3 pledgers)',
            '3,800.00', '3,400.00', '600.00'] as $expected) {
            $this->assertStringContainsString($expected, $html);
        }
        $this->assertStringContainsString('page_text', $html);   // page numbers
    }

    public function test_a_search_keeps_matches_only_and_says_so(): void
    {
        $this->pledge('Kofi', 'Mensah', 1000);
        $this->pledge('Ama', 'Boateng', 2500);
        $html = $this->html('boateng');

        $this->assertStringContainsString('Ama Boateng', $html);
        $this->assertStringNotContainsString('Kofi Mensah', $html);
        $this->assertStringContainsString('1 of 2 pledgers', $html);
        $this->assertStringContainsString('GHS 3,500.00', $html);   // the campaign total stays whole
        $this->assertStringContainsString('TOTAL (1 pledger)', $html);
    }

    public function test_private_data_and_html_in_names_stay_safe(): void
    {
        $this->pledge('<b>Bold</b>', 'Name', 100);
        $html = $this->html();

        foreach (['0244000111', '-secret@example.test', 'PRIVATE-NOTE'] as $private) {
            $this->assertStringNotContainsString($private, $html);
        }
        $this->assertStringNotContainsString('<b>Bold</b>', $html);
        $this->assertStringContainsString('&lt;b&gt;Bold&lt;/b&gt; Name', $html);
    }

    public function test_an_empty_campaign_still_makes_a_pdf(): void
    {
        $this->as('Super Admin')->get(route('harvests.export.pdf', $this->harvest))->assertOk();
        $this->assertStringContainsString('No pledgers on this campaign yet', $this->html());
        $this->assertStringContainsString('TOTAL (0 pledgers)', $this->html());
    }

    public function test_a_list_over_the_limit_goes_back_to_the_page_with_advice_and_a_search_gets_through(): void
    {
        config(['harvest.pdf_max_pledgers' => 2]);
        $this->pledge('Kofi', 'Mensah', 100);
        $this->pledge('Ama', 'Boateng', 100);
        $this->pledge('Yaw', 'Over', 100);
        $this->as('Super Admin');

        $this->get(route('harvests.export.pdf', $this->harvest))
            ->assertRedirect(route('harvests.show', $this->harvest))
            ->assertSessionHasErrors(['pdf' => 'This list has 3 pledgers, too many for a PDF (at most 2). Use Export Excel, or type a search to narrow the list first.']);
        $this->followingRedirects()->get(route('harvests.export.pdf', $this->harvest))->assertOk()->assertSee('too many for a PDF');

        $this->get(route('harvests.export.pdf', ['harvest' => $this->harvest, 'q' => 'ama']))->assertOk();
        $this->get(route('harvests.export.xlsx', $this->harvest))->assertOk();   // Excel has no limit
    }

    public function test_it_needs_the_same_permission_as_the_page(): void
    {
        $this->get(route('harvests.export.pdf', $this->harvest))->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->get(route('harvests.export.pdf', $this->harvest))->assertForbidden();
        $this->as('Pledge Officer')->get(route('harvests.export.pdf', $this->harvest))->assertOk();
    }

    public function test_the_page_has_both_buttons_and_exporting_changes_nothing(): void
    {
        $this->pledge('Kofi', 'Mensah', 100, 40);
        $this->as('Super Admin');
        $this->get(route('harvests.show', $this->harvest))
            ->assertSee(route('harvests.export.pdf', $this->harvest), false)->assertSee('Export PDF')->assertSee('Export Excel');

        $count = fn () => [Pledge::count(), PledgePayment::count(), Transaction::count(), JournalEntry::count(), (float) PledgePayment::sum('amount')];
        $before = $count();
        $this->get(route('harvests.export.pdf', $this->harvest))->assertOk();
        $this->get(route('harvests.export.pdf', ['harvest' => $this->harvest, 'q' => 'kofi']))->assertOk();
        $this->assertSame($before, $count());
    }
}
