<?php

namespace Tests\Feature\Harvest;

use App\Models\Account;
use App\Models\Harvest;
use App\Models\Member;
use App\Models\Pledge;
use App\Models\PledgePayment;
use App\Models\PledgePurpose;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Tests\TestCase;

class HarvestExcelExportTest extends TestCase
{
    use RefreshDatabase;

    private Harvest $harvest;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        Account::create(['code' => '4300', 'name' => 'Harvest Income', 'type' => 'Income', 'is_group' => false, 'is_active' => true, 'sort_order' => 1]);
        Account::create(['code' => '1100', 'name' => 'Cash on Hand', 'type' => 'Asset', 'is_group' => false, 'is_active' => true, 'sort_order' => 1]);
        $this->harvest = Harvest::create(['name' => '2026 End of Year Harvest', 'year' => 2026, 'target_amount' => 20000, 'status' => 'Active']);
    }

    private function as(string $role): static
    {
        return $this->actingAs(User::factory()->create()->assignRole($role));
    }

    private function pledge(string $first, string $last, float $amount, float $paid = 0, array $extra = []): Pledge
    {
        $pledge = Pledge::create($extra + [
            'member_id' => Member::create(['first_name' => $first, 'last_name' => $last, 'phone' => '0244000111', 'email' => strtolower(preg_replace('/[^A-Za-z0-9]/', '', $first . $last)) . '-secret@example.test'])->id,
            'pledge_purpose_id' => PledgePurpose::where('name', 'Harvest')->value('id'), 'harvest_id' => $this->harvest->id,
            'amount_pledged' => $amount, 'date_pledged' => '2026-08-10', 'status' => 'Active', 'notes' => 'PRIVATE-NOTE',
        ]);
        if ($paid > 0) {
            $pledge->payments()->create(['amount' => $paid, 'payment_date' => '2026-11-10', 'payment_method' => 'Cash']);
        }

        return $pledge;
    }

    private function sheet(?string $q = null, ?Harvest $harvest = null): Worksheet
    {
        $response = $this->get(route('harvests.export.xlsx', ['harvest' => $harvest ?? $this->harvest] + ($q === null ? [] : ['q' => $q])))->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'hx') . '.xlsx';
        file_put_contents($path, $response->streamedContent());
        $book = IOFactory::load($path);
        unlink($path);

        return $book->getActiveSheet();
    }

    /** The pledger rows (below the header row 7) as name => [pledged, paid, balance]. */
    private function rows(Worksheet $s): array
    {
        $out = [];
        for ($r = 8; $s->getCell("A{$r}")->getValue() !== 'TOTAL'; $r++) {
            $out[$s->getCell("B{$r}")->getValue()] = [(float) $s->getCell("D{$r}")->getValue(), (float) $s->getCell("E{$r}")->getValue(), (float) $s->getCell("F{$r}")->getValue()];
        }

        return $out;
    }

    public function test_the_rows_and_totals_equal_the_page_including_finance_linked_money_and_leaving_out_cancelled(): void
    {
        $this->pledge('Kofi', 'Mensah', 1000, 400);
        $this->pledge('Ama', 'Boateng', 2500, 2500);
        $this->pledge('Yaw', 'Over', 300, 500);
        $this->pledge('Gone', 'Cancelled', 900, 90)->update(['status' => 'Cancelled']);
        // Finance-linked: harvest money recorded in Finance for this member.
        $linked = $this->pledge('Efua', 'Linked', 1000);
        $this->as('Super Admin')->post(route('finance.store'), [
            'type' => 'Harvest', 'account_id' => Account::where('code', '4300')->value('id'),
            'cash_account_id' => Account::where('code', '1100')->value('id'), 'category' => 'Income',
            'amount' => '250.00', 'transaction_date' => '2026-11-15', 'payment_method' => 'Cash',
            'status' => 'Confirmed', 'harvest_id' => $this->harvest->id, 'member_id' => $linked->member_id,
        ])->assertSessionHasNoErrors();
        $this->assertSame(250.0, (float) PledgePayment::where('pledge_id', $linked->id)->sum('amount'));

        $page  = $this->get(route('harvests.show', $this->harvest))->assertOk()->viewData('list');
        $sheet = $this->sheet();

        $this->assertEquals(['Kofi Mensah' => [1000, 400, 600], 'Ama Boateng' => [2500, 2500, 0], 'Yaw Over' => [300, 500, 0], 'Efua Linked' => [1000, 250, 750]], $this->rows($sheet));
        foreach ($page->rows() as $i => $row) {
            $r = 8 + $i;
            $this->assertSame($row['name'], $sheet->getCell("B{$r}")->getValue());
            $this->assertEquals($row['pledged'], $sheet->getCell("D{$r}")->getValue());
            $this->assertEquals($row['paid'], $sheet->getCell("E{$r}")->getValue());
            $this->assertEquals($row['balance'], $sheet->getCell("F{$r}")->getValue());
        }

        $total = 8 + $page->rows()->count();
        $this->assertSame('TOTAL', $sheet->getCell("A{$total}")->getValue());
        $this->assertEquals($page->rowTotals()['pledged'], $sheet->getCell("D{$total}")->getCalculatedValue());
        $this->assertEquals($page->rowTotals()['paid'], $sheet->getCell("E{$total}")->getCalculatedValue());
        $this->assertEquals($page->rowTotals()['balance'], $sheet->getCell("F{$total}")->getCalculatedValue());

        $c = $page->campaignTotals();
        $this->assertSame(['Target', 'Total Pledged', 'Collected', 'Outstanding'], [$sheet->getCell('B4')->getValue(), $sheet->getCell('C4')->getValue(), $sheet->getCell('D4')->getValue(), $sheet->getCell('E4')->getValue()]);
        $this->assertEquals([$c['target'], $c['pledged'], $c['collected'], $c['outstanding']],
            [$sheet->getCell('B5')->getValue(), $sheet->getCell('C5')->getValue(), $sheet->getCell('D5')->getValue(), $sheet->getCell('E5')->getValue()]);
        // Whole campaign: the column totals are the campaign's Total Pledged, Collected and Outstanding.
        $this->assertEquals($c['pledged'], $sheet->getCell("D{$total}")->getCalculatedValue());
        $this->assertEquals($c['collected'], $sheet->getCell("E{$total}")->getCalculatedValue());
        $this->assertEquals($c['outstanding'], $sheet->getCell("F{$total}")->getCalculatedValue());
        $this->assertArrayNotHasKey('Gone Cancelled', $this->rows($sheet));
    }

    public function test_money_is_formatted_and_the_header_row_is_frozen(): void
    {
        $this->pledge('Kofi', 'Mensah', 1234.5, 100);
        $this->as('Super Admin');
        $sheet = $this->sheet();

        $this->assertSame('#,##0.00', $sheet->getStyle('D8')->getNumberFormat()->getFormatCode());
        $this->assertSame('A8', $sheet->getFreezePane());
        $this->assertSame('Reference', $sheet->getCell('C7')->getValue());
    }

    public function test_a_search_term_keeps_only_matches_and_no_term_exports_everyone(): void
    {
        $this->pledge('Kofi', 'Mensah', 100);
        $this->pledge('Ama', 'Boateng', 200);
        $this->as('Super Admin');

        $this->assertCount(2, $this->rows($this->sheet()));
        $this->assertCount(2, $this->rows($this->sheet('   ')));
        $filtered = $this->sheet('BOATENG');
        $this->assertSame(['Ama Boateng'], array_keys($this->rows($filtered)));
        $this->assertStringContainsString('Filtered by "BOATENG" (1 of 2 pledgers)', $filtered->getCell('A3')->getValue());
        // The four campaign figures stay the whole campaign's.
        $this->assertEquals(300, $filtered->getCell('C5')->getValue());
    }

    public function test_a_name_starting_with_a_formula_character_is_written_as_text(): void
    {
        foreach (['=1+1', '+SUM(A1)', '-2', '@x'] as $i => $evil) {
            $this->pledge($evil, 'Ztest' . $i, 100 + $i);
        }
        $this->as('Super Admin');
        $sheet = $this->sheet();

        for ($r = 8; $r < 12; $r++) {
            $cell = $sheet->getCell("B{$r}");
            $this->assertSame(DataType::TYPE_STRING, $cell->getDataType(), $cell->getValue());
            $this->assertMatchesRegularExpression('/^[=+\-@]/', $cell->getValue());
        }
    }

    public function test_private_data_stays_out_of_the_workbook(): void
    {
        $this->pledge('Kofi', 'Mensah', 100);
        $this->as('Super Admin');
        $sheet = $this->sheet();

        $all = json_encode($sheet->toArray());
        foreach (['0244000111', '-secret@example.test', 'PRIVATE-NOTE'] as $private) {
            $this->assertStringNotContainsString($private, $all);
        }
        $this->assertSame('H', $sheet->getHighestColumn());
    }

    public function test_an_empty_campaign_exports_and_the_file_name_is_safe(): void
    {
        $this->as('Super Admin');
        $this->assertSame([], $this->rows($this->sheet()));

        $odd = Harvest::create(['name' => 'Ré/vival "2026"; ..\\x', 'year' => 2026, 'target_amount' => 1, 'status' => 'Active']);
        $disposition = $this->get(route('harvests.export.xlsx', $odd))->assertOk()->headers->get('content-disposition');
        $this->assertMatchesRegularExpression('/filename=Harvest-Pledgers-[A-Za-z0-9-]+-\d{8}\.xlsx/', $disposition);
        $this->assertMatchesRegularExpression('/-filtered\.xlsx/', $this->get(route('harvests.export.xlsx', ['harvest' => $odd, 'q' => 'x']))->headers->get('content-disposition'));
    }

    public function test_it_needs_the_same_permission_as_the_page(): void
    {
        $this->get(route('harvests.export.xlsx', $this->harvest))->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->get(route('harvests.export.xlsx', $this->harvest))->assertForbidden();
        $this->as('Pledge Officer')->get(route('harvests.export.xlsx', $this->harvest))->assertOk();
    }

    public function test_the_page_has_the_button_and_exporting_changes_nothing(): void
    {
        $this->pledge('Kofi', 'Mensah', 100, 40);
        $this->as('Super Admin');
        $this->get(route('harvests.show', $this->harvest))->assertSee(route('harvests.export.xlsx', $this->harvest), false)->assertSee('Export Excel');

        $before = [Pledge::count(), PledgePayment::count(), Transaction::count(), \App\Models\JournalEntry::count()];
        $this->sheet();
        $this->sheet('kofi');
        $this->assertSame($before, [Pledge::count(), PledgePayment::count(), Transaction::count(), \App\Models\JournalEntry::count()]);
    }
}
