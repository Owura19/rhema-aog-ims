<?php

namespace Tests\Feature\FinanceHistory;

use App\Exports\FinanceExport;
use App\Exports\FinanceFigures;
use PhpOffice\PhpSpreadsheet\IOFactory;

/** The monthly statement: Jan-Jun from history, July "No records", Aug onward live, Harvest and Project mirrored. */
class MonthlyIncomeExpenditureTest extends HistoryTestCase
{
    private function figures(int $year = 2026): array
    {
        return (new FinanceFigures($year))->build();
    }

    private function row(array $block, string $ref): array
    {
        return collect($block['rows'])->firstWhere('ref', $ref);
    }

    private function live(): void
    {
        $this->tx('Harvest', '4300', '1000.00', date: '2026-08-10');
        $this->tx('Project Offering', '4500', '400.00', date: '2026-08-12');
        $this->tx('Tithe', '4200', '700.00', date: '2026-09-02');
        $this->tx('Expense', '5201', '90.00', 'Expense', '2026-08-15');
    }

    public function test_january_and_february_come_from_the_history_and_the_totals_match_the_workbook(): void
    {
        $this->importWorkbook();
        $f = $this->figures();

        $this->assertSame(['history', 'history', 'none', 'none', 'none', 'none', 'none', 'live', 'live', 'live', 'live', 'live'], array_values($f['sources']));
        $this->assertSame([100000, 200000, 50000, 30000, 15000], array_map(fn ($ref) => $this->row($f['income'], $ref)['months'][1], ['A1', 'A2', 'A3', 'A5', 'A6']));
        $this->assertSame(100000, $this->row($f['income'], 'A2')['months'][2]);
        $this->assertSame([495000, 165000], [$f['income']['total'], $f['expense']['total']]);
        $this->assertSame(330000, $f['income']['total'] - $f['expense']['total']);
        $this->assertSame([40000, 20000, 25000], [$this->row($f['expense'], 'B1')['months'][1], $this->row($f['expense'], 'B2')['months'][1], $this->row($f['expense'], 'B3')['months'][2]]);
    }

    public function test_july_and_months_never_imported_are_no_records_not_zeros(): void
    {
        $this->importWorkbook();
        $this->tx('Tithe', '4200', '999.00', date: '2026-07-04');   // stray: July has no records, whatever the ledger holds
        $this->tx('Tithe', '4200', '999.00', date: '2026-03-04');   // March was never imported
        $f = $this->figures();

        $this->assertSame([3, 4, 5, 6, 7], $f['no_records']);
        $this->assertSame(0, $this->row($f['income'], 'A2')['months'][7]);
        $this->assertSame(0, $this->row($f['income'], 'A2')['months'][3]);

        $sheet = (new FinanceExport(2026))->spreadsheet()->getSheetByName('IE');
        $this->assertSame('No records', $sheet->getCell('J8')->getValue(), 'July of the first income row');
        $this->assertSame('No records', $sheet->getCell('J5')->getValue(), 'and its source heading');
        $this->assertSame('History', $sheet->getCell('D5')->getValue());
        $this->assertSame('Ledger', $sheet->getCell('K5')->getValue());
        $this->assertSame(1000.0, (float) $sheet->getCell('D8')->getValue(), 'January General Offering');
    }

    public function test_august_onward_comes_live_from_the_ledger_and_history_months_ignore_the_ledger(): void
    {
        $this->importWorkbook();
        $this->live();
        $this->tx('Tithe', '4200', '555.00', date: '2026-01-20');   // January's ledger money is not used: history is
        $f = $this->figures();

        $this->assertSame(200000, $this->row($f['income'], 'A2')['months'][1]);
        $this->assertSame(70000, $this->row($f['income'], 'A2')['months'][9]);
        $this->assertSame(100000, $this->row($f['income'], 'A3')['months'][8]);
        $this->assertSame(9000, $this->row($f['expense'], 'B1')['months'][8]);
    }

    public function test_harvest_and_project_are_repeated_on_the_expenditure_side_every_month_live_too(): void
    {
        $this->importWorkbook();
        $this->live();
        $f = $this->figures();

        foreach ([1, 8] as $m) {
            $this->assertSame($this->row($f['income'], 'A3')['months'][$m], $this->row($f['expense'], 'B4')['months'][$m], "month {$m}");
            $this->assertSame($this->row($f['income'], 'A5')['months'][$m], $this->row($f['expense'], 'B5')['months'][$m], "month {$m}");
        }
        $this->assertSame([100000, 40000], [$this->row($f['expense'], 'B4')['months'][8], $this->row($f['expense'], 'B5')['months'][8]]);
        $this->assertSame(0, $f['expense']['unclassified']['total']);

        // and the expenditure total is the real expenditure plus those two lines
        $real = array_sum(array_map(fn ($ref) => $this->row($f['expense'], $ref)['total'], ['B1', 'B2', 'B3']));
        $this->assertSame($real + $this->row($f['income'], 'A3')['total'] + $this->row($f['income'], 'A5')['total'], $f['expense']['total']);
    }

    public function test_the_notes_name_the_sub_lines_and_always_add_up_to_their_row(): void
    {
        $this->importWorkbook();
        $f = $this->figures();

        $others = collect($this->row($f['income'], 'A6')['accounts'])->keyBy('name');
        $this->assertSame([10000, 5000], [$others['Satellite Churches']['months'][1], $others['Seed Sowing']['months'][1]]);

        $departmentals = collect($this->row($f['expense'], 'B2')['accounts'])->keyBy('name');
        $this->assertSame([12000, 8000], [$departmentals['Funeral Dept']['months'][1], $departmentals['Transport (Bus)']['months'][1]]);
        $this->assertArrayNotHasKey('Not itemised', $departmentals->all(), 'sub-lines add up exactly, so nothing is left over');

        // a line given with no sub-lines at all is still allowed; its note shows it whole
        $this->assertSame(['Not itemised'], collect($this->row($f['income'], 'A2')['accounts'])->pluck('name')->all());

        foreach (['income', 'expense'] as $side) {
            foreach ($f[$side]['rows'] as $row) {
                $sum = array_fill(1, 12, 0);
                foreach ($row['accounts'] as $account) {
                    foreach ($account['months'] as $m => $pesewas) {
                        $sum[$m] += $pesewas;
                    }
                }
                $this->assertSame($row['months'], $sum, "{$row['ref']} note adds up");
            }
        }
    }

    public function test_a_history_sub_line_and_a_live_account_with_the_same_name_share_a_line(): void
    {
        $this->importWorkbook();
        $this->tx('Expense', '5101', '75.00', 'Expense', '2026-09-03');   // the live Funeral Dept account
        $f = $this->figures();

        $funeral = collect($this->row($f['expense'], 'B2')['accounts'])->where('name', 'Funeral Dept');
        $this->assertCount(1, $funeral);
        $this->assertSame([12000, 7500], [$funeral->first()['months'][1], $funeral->first()['months'][9]]);
    }

    public function test_revival_history_and_live_money_share_one_line_each_on_the_income_and_expense_side(): void
    {
        // The workbook spells it two ways: Revival/Retreat/Seminar (income, Others) and Retreat/Revival/Seminar (expense, Others)
        $csv = $this->csv(
            ['2026,1,income,Others,Seed Sowing,50.00' => '2026,1,income,Others,Revival/Retreat/Seminar,50.00'],
            ['2026,2,expense,Others,Retreat/Revival/Seminar,250.00'],
        );
        $this->importWorkbook($csv);
        $this->tx('Other', '4706', '30.00', date: '2026-09-04');                 // live income, Revival/Retreat/Seminars
        $this->tx('Expense', '5308', '70.00', 'Expense', '2026-09-03');          // live expense, Retreat/Revival/Seminar
        $f = $this->figures();

        $income = collect($this->row($f['income'], 'A6')['accounts'])->where('name', 'Revival/Retreat/Seminar');
        $this->assertCount(1, $income, 'one income line, not a history line and a live line');
        $this->assertSame(['4706', 5000, 3000], [$income->first()['code'], $income->first()['months'][1], $income->first()['months'][9]]);

        $expense = collect($this->row($f['expense'], 'B3')['accounts'])->where('name', 'Retreat/Revival/Seminar');
        $this->assertCount(1, $expense, 'one expense line, not a history line and a live line');
        $this->assertSame(['5308', 25000, 7000], [$expense->first()['code'], $expense->first()['months'][2], $expense->first()['months'][9]]);

        // and the other spelling is not a second line on the wrong side
        $this->assertCount(0, collect($this->row($f['expense'], 'B3')['accounts'])->where('name', 'Revival/Retreat/Seminar'));
        $this->assertCount(0, collect($this->row($f['income'], 'A6')['accounts'])->where('name', 'Retreat/Revival/Seminar'));
    }

    public function test_other_years_are_all_live_and_untouched_by_the_history(): void
    {
        $this->importWorkbook();
        $this->tx('Tithe', '4200', '10.00', date: '2025-07-04');
        $f = $this->figures(2025);

        $this->assertSame([], $f['no_records']);
        $this->assertSame(1000, $this->row($f['income'], 'A2')['months'][7]);
    }

    public function test_a_payment_the_weekly_report_leaves_out_is_counted_here_with_a_footnote(): void
    {
        $tx = $this->tx('Expense', '5101', '3200.00', 'Expense', '2026-12-03');
        $tx->forceFill(['weekly_report_excluded' => true, 'reference' => 'TXN-01534'])->save();
        $f = $this->figures();

        $this->assertSame(320000, $this->row($f['expense'], 'B2')['months'][12], 'still in the monthly figures');
        $this->assertSame('TXN-01534', $f['footnotes'][0]['reference']);
        $this->assertSame(320000, $f['footnotes'][0]['amount']);

        $this->actingAs($this->user('Finance Officer'))->get(route('finance.monthly-ie'))->assertOk()
            ->assertSee('left out of the Weekly Report totals')->assertSee('TXN-01534');

        $sheet = (new FinanceExport(2026))->spreadsheet()->getSheetByName('IE');
        $text = collect($sheet->toArray(null, true, false))->flatten()->implode('|');
        $this->assertStringContainsString('left out of the Weekly Report totals', $text);
        $this->assertStringContainsString('TXN-01534', $text);
    }

    public function test_a_year_with_nothing_flagged_has_no_footnote(): void
    {
        $this->assertSame([], $this->figures()['footnotes']);
        $this->actingAs($this->user('Finance Officer'))->get(route('finance.monthly-ie'))->assertOk()->assertDontSee('left out of the Weekly Report totals');
    }

    // ── the screen and the Excel ──────────────────────────────

    public function test_the_screen_shows_history_ledger_and_no_records_and_the_excel_has_the_same_figures(): void
    {
        $this->importWorkbook();
        $this->live();

        $page = $this->actingAs($this->user('Finance Officer'))->get(route('finance.monthly-ie', ['year' => 2026]))->assertOk();
        $page->assertSee('Monthly Income &amp; Expenditure — 2026', false)->assertSee('History')->assertSee('Ledger')->assertSee('No records')
            ->assertSee('2,000.00')->assertSee('1,000.00');

        $response = $this->actingAs($this->user('Finance Officer'))->get(route('finance.export', ['year' => 2026]))->assertOk();
        $file = tempnam(sys_get_temp_dir(), 'ie');
        file_put_contents($file, $response->streamedContent());
        $book = IOFactory::load($file);
        unlink($file);
        $ie = $book->getSheetByName('IE');
        $this->assertSame(2000.0, (float) $ie->getCell('D9')->getValue(), 'January Tithe');
        $this->assertSame('No records', $ie->getCell('J9')->getValue(), 'July Tithe');
        $this->assertSame(700.0, (float) $ie->getCell('L9')->getValue(), 'September Tithe, from the ledger');
    }

    public function test_who_may_open_the_screen(): void
    {
        foreach (['Super Admin', 'Finance Officer', 'Office Staff', 'Pastor'] as $role) {
            $this->actingAs($this->user($role))->get(route('finance.monthly-ie'))->assertOk();
        }
        foreach (['Usher', 'Member', 'HOD'] as $role) {
            $this->actingAs($this->user($role))->get(route('finance.monthly-ie'))->assertForbidden();
        }
        auth()->logout();
        $this->get(route('finance.monthly-ie'))->assertRedirect(route('login'));
    }

    public function test_a_year_that_is_not_a_number_is_the_current_year(): void
    {
        $this->actingAs($this->user('Finance Officer'))->get(route('finance.monthly-ie', ['year' => 'abc']))->assertOk()->assertSee((string) now()->year);
    }
}
