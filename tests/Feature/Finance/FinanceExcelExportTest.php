<?php

namespace Tests\Feature\Finance;

use App\Exports\FinanceExport;
use App\Exports\FinanceFigures;
use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\ChartOfAccountsSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Tests\TestCase;

/** The Excel finance export: every row built from the account, every sheet adding up to its total. */
class FinanceExcelExportTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(ChartOfAccountsSeeder::class);
        $this->admin = User::factory()->create()->assignRole('Super Admin');

        // These tests put live money in Jan-Mar 2026, which the real config takes from the history import
        // instead; MonthlyIncomeExpenditureTest covers that. Here the history is off, so every month is live.
        config(['weekly_report.excel.history' => null]);

        // As on the live chart (the seeder is the chart of a new install).
        $this->account('4409', 'House of Praise A/G', 'Income', '4400');
        $this->account('4410', 'Maranatha A/G', 'Income', '4400');
        $this->account('4411', 'Exchange of Pulpit', 'Income', '4400');
        $this->account('4412', 'Donation Received', 'Income', '4400');
        $this->account('4413', 'Unknown Mobile Money', 'Income', '4400');
        $this->account('4712', 'Seed Sowing', 'Income', '4700');
        $this->account('5316', 'Bank Charges', 'Expense', '5300');
        $this->account('4999', 'An account no row lists', 'Income');
        $this->account('5999', 'An expense account no row lists', 'Expense');
    }

    private function account(string $code, string $name, string $type, ?string $parent = null): Account
    {
        return Account::create(['code' => $code, 'name' => $name, 'type' => $type, 'is_group' => false, 'is_active' => true,
            'parent_id' => $parent ? Account::where('code', $parent)->sole()->id : null, 'sort_order' => (int) $code]);
    }

    private function tx(string $type, ?string $code, string $amount, string $category = 'Income', string $date = '2026-09-14', string $status = 'Confirmed'): Transaction
    {
        return Transaction::create(['type' => $type, 'category' => $category, 'account_id' => $code ? Account::where('code', $code)->sole()->id : null,
            'amount' => $amount, 'transaction_date' => $date, 'payment_method' => 'Cash', 'status' => $status]);
    }

    /** One year of money across every kind of row. */
    private function money(): void
    {
        $this->tx('Harvest', '4300', '1000.50');
        $this->tx('Pledge', '4300', '200.00', date: '2026-10-02');
        $this->tx('Project Offering', '4500', '700.00', date: '2026-08-03');
        $this->tx('Tithe', '4200', '3000.00');
        $this->tx('Offering', '4101', '40.00', date: '2026-01-04');
        $this->tx('Offering', '4104', '10.00', date: '2026-01-06');
        $this->tx('Departments', '4401', '60.00');
        $this->tx('Seed', '4712', '25.00');
        $this->tx('Other', '4702', '15.25', date: '2026-12-31');
        // Money the rows cannot take: no account, an account no row lists, and the wrong kind of account.
        $this->tx('Other', null, '11.11');
        $this->tx('Other', '4999', '22.22');
        $this->tx('Other', '5101', '5.00');
        // Expenditure
        $this->tx('Expense', '5101', '100.00', 'Expense');
        $this->tx('Expense', '5201', '200.50', 'Expense', '2026-03-03');
        $this->tx('Expense', '5301', '300.00', 'Expense', '2026-03-04');
        $this->tx('Expense', '5316', '12.00', 'Expense', '2026-03-05');
        $this->tx('Expense', null, '3.33', 'Expense');
        $this->tx('Expense', '4101', '4.44', 'Expense');
        $this->tx('Expense', '5999', '6.66', 'Expense');
        // Never counted: not confirmed, another year, deleted
        $this->tx('Harvest', '4300', '9999.00', status: 'Pending');
        $this->tx('Harvest', '4300', '9999.00', status: 'Cancelled');
        $this->tx('Harvest', '4300', '9999.00', date: '2025-09-14');
        $this->tx('Harvest', '4300', '9999.00')->delete();
    }

    private function book(int $year = 2026): Spreadsheet
    {
        return (new FinanceExport($year))->spreadsheet();
    }

    private function num(mixed $value): int
    {
        return is_numeric($value) ? (int) round((float) $value * 100) : 0;
    }

    /**
     * The sheet's lines under a heading in column A (up to and including its total row),
     * label => the pesewas of each figure column.
     *
     * @return array<string, list<int>>
     */
    private function lines(Worksheet $sheet, string $heading, string $totalLabel, string $first, string $last): array
    {
        $found = [];
        $inside = false;
        foreach (range(1, $sheet->getHighestRow()) as $row) {
            if (str_starts_with((string) $sheet->getCell("A{$row}")->getValue(), $heading)) {
                $inside = true;
                continue;
            }
            $label = (string) $sheet->getCell("B{$row}")->getValue();
            if ($inside && $label !== '') {
                $found[$label] = array_map(fn ($col) => $this->num($sheet->getCell("{$col}{$row}")->getValue()), $this->columns($first, $last));
                if ($label === $totalLabel) {
                    break;
                }
            }
        }

        return $found;
    }

    private function columns(string $first, string $last): array
    {
        $columns = [];
        $end = $last;
        $end++;   // one past the last column
        for ($c = $first; $c !== $end; $c++) {
            $columns[] = $c;
        }

        return $columns;
    }

    /** What the rows add up to must be the total, in every month and for the year. */
    private function assertAdds(array $lines, string $totalLabel, string $sheetName): void
    {
        $total = $lines[$totalLabel];
        unset($lines[$totalLabel]);
        $this->assertArrayHasKey('Unclassified', $lines, $sheetName);
        $this->assertSame($total, array_map('array_sum', array_map(null, ...array_values($lines))), "{$sheetName}: {$totalLabel}");
    }

    private function sheet(string $name, ?Spreadsheet $book = null): Worksheet
    {
        return ($book ?? $this->book())->getSheetByName($name);
    }

    // ── the sheets ────────────────────────────────────────────

    public function test_the_ie_sheet_shows_harvest_and_project_offering_and_adds_up(): void
    {
        $this->money();
        $sheet = $this->sheet('IE');
        $income = $this->lines($sheet, 'A   INCOME', 'TOTAL INCOME', 'D', 'P');
        $expense = $this->lines($sheet, 'B   EXPENDITURE', 'TOTAL EXPENDITURE', 'D', 'P');
        $year = fn (array $lines) => array_map(fn (array $figures) => $figures[12], $lines);

        $this->assertSame(['General Offering', 'Tithe', 'Harvest Proceeds', 'Departmental Proceeds', 'Project Offering', 'Others', 'Unclassified', 'TOTAL INCOME'], array_keys($income));
        $this->assertSame([
            'General Offering' => 5000, 'Tithe' => 300000, 'Harvest Proceeds' => 120050, 'Departmental Proceeds' => 6000, 'Project Offering' => 70000,
            'Others' => 4025, 'Unclassified' => 3833, 'TOTAL INCOME' => 508908,
        ], $year($income));   // Seed Sowing (25.00) is in Others with the 15.25
        // Administration first, then Departmentals; Harvest and Project repeat their income lines
        $this->assertSame(['Administration', 'Departmentals', 'Others', 'Harvest Proceeds', 'Project Offering', 'Unclassified', 'TOTAL EXPENDITURE'], array_keys($expense));
        $this->assertSame([
            'Administration' => 51250, 'Departmentals' => 10000, 'Others' => 0, 'Harvest Proceeds' => 120050, 'Project Offering' => 70000,
            'Unclassified' => 1443, 'TOTAL EXPENDITURE' => 252743,
        ], $year($expense));

        $this->assertAdds($income, 'TOTAL INCOME', 'IE');
        $this->assertAdds($expense, 'TOTAL EXPENDITURE', 'IE');

        // The months are right too: the harvest is in September and October.
        $harvest = $income['Harvest Proceeds'];
        $this->assertSame([8 => 100050, 9 => 20000], [8 => $harvest[8], 9 => $harvest[9]]);   // September, October
        $this->assertSame(array_sum([100050, 20000]), $harvest[12]);
    }

    public function test_the_actuals_sheet_has_the_same_rows_and_adds_up(): void
    {
        $this->money();
        $sheet = $this->sheet('ACTUALS');
        $income = $this->lines($sheet, 'A   INCOME', 'TOTAL INCOME', 'C', 'O');
        $expense = $this->lines($sheet, 'B   EXPENDITURE', 'TOTAL EXPENDITURE', 'C', 'O');

        $this->assertSame(['General Offering', 'Tithe', 'Harvest Proceeds', 'Departmental Proceeds', 'Project Offering', 'Others', 'Unclassified', 'TOTAL INCOME'], array_keys($income));
        $this->assertSame(120050, $income['Harvest Proceeds'][12]);
        $this->assertSame(70000, $income['Project Offering'][12]);
        $this->assertSame(['Administration', 'Departmentals', 'Others', 'Harvest Proceeds', 'Project Offering', 'Unclassified', 'TOTAL EXPENDITURE'], array_keys($expense));
        $this->assertAdds($income, 'TOTAL INCOME', 'ACTUALS');
        $this->assertAdds($expense, 'TOTAL EXPENDITURE', 'ACTUALS');

        // and agrees with the IE sheet
        $ie = $this->lines($this->sheet('IE'), 'A   INCOME', 'TOTAL INCOME', 'D', 'P');
        $this->assertSame(array_values($ie), array_values($income));
    }

    /** @return array{list<int>, array<string, list<int>>} the overall total and each subtotal */
    private function subtotals(string $name): array
    {
        $sheet = $this->sheet($name);
        $overall = null;
        $subtotals = [];
        foreach (range(1, $sheet->getHighestRow()) as $row) {
            $label = (string) $sheet->getCell("B{$row}")->getValue();
            $figures = array_map(fn ($col) => $this->num($sheet->getCell("{$col}{$row}")->getValue()), $this->columns('C', 'O'));
            if ($label === 'OVERALL TOTAL') {
                $overall = $figures;
            } elseif (str_starts_with($label, 'SUBTOTAL — ')) {
                $subtotals[substr($label, strlen('SUBTOTAL — '))] = $figures;
            }
        }

        return [$overall, $subtotals];
    }

    public function test_the_income_note_lists_the_accounts_and_its_subtotals_add_up_to_the_overall_total(): void
    {
        $this->money();
        [$overall, $subtotals] = $this->subtotals('INCOME NOTE');

        $this->assertSame(['A1', 'A2', 'A3', 'A4', 'A5', 'A6', 'Unclassified'], array_keys($subtotals));
        $this->assertSame($overall, array_map('array_sum', array_map(null, ...array_values($subtotals))));
        $this->assertSame(508908, $overall[12]);
        $this->assertSame([120050, 70000, 4025, 3833], [$subtotals['A3'][12], $subtotals['A5'][12], $subtotals['A6'][12], $subtotals['Unclassified'][12]]);

        // each section names its accounts: harvest has account 4300, the unclassified section what could not be placed
        $sheet = $this->sheet('INCOME NOTE');
        $cells = [];
        foreach (range(1, $sheet->getHighestRow()) as $row) {
            $cells[(string) $sheet->getCell("A{$row}")->getValue() . '|' . (string) $sheet->getCell("B{$row}")->getValue()] = $this->num($sheet->getCell("O{$row}")->getValue());
        }
        $this->assertSame(120050, $cells['4300|Harvest Proceeds']);
        $this->assertSame(70000, $cells['4500|Project Offering']);
        $this->assertSame(2500, $cells['4712|Seed Sowing']);
        $this->assertSame(1111, $cells['|(no account)']);
        $this->assertSame(2222, $cells['4999|An account no row lists (Income account)']);
        $this->assertSame(500, $cells['5101|Funeral Dept (Expense account)']);
    }

    public function test_the_expenditure_note_lists_the_accounts_and_adds_up_to_the_overall_total(): void
    {
        $this->money();
        [$overall, $subtotals] = $this->subtotals('EXPENDITURE NOTE');

        $this->assertSame(['B1', 'B2', 'B3', 'B4', 'B5', 'Unclassified'], array_keys($subtotals));
        $this->assertSame($overall, array_map('array_sum', array_map(null, ...array_values($subtotals))));
        $this->assertSame([252743, 51250, 10000, 0, 120050, 70000, 1443], [$overall[12], $subtotals['B1'][12], $subtotals['B2'][12], $subtotals['B3'][12], $subtotals['B4'][12], $subtotals['B5'][12], $subtotals['Unclassified'][12]]);

        $sheet = $this->sheet('EXPENDITURE NOTE');
        $cells = [];
        foreach (range(1, $sheet->getHighestRow()) as $row) {
            $cells[(string) $sheet->getCell("A{$row}")->getValue() . '|' . (string) $sheet->getCell("B{$row}")->getValue()] = $this->num($sheet->getCell("O{$row}")->getValue());
        }
        $this->assertSame(10000, $cells['5101|Funeral Dept']);
        $this->assertSame(1200, $cells['5316|Bank Charges']);
        $this->assertSame(444, $cells['4101|Executive (English) Service (Income account)']);
    }

    public function test_the_totals_are_every_confirmed_transaction_of_the_year(): void
    {
        $this->money();
        $income = $this->lines($this->sheet('IE'), 'A   INCOME', 'TOTAL INCOME', 'D', 'P')['TOTAL INCOME'][12];
        $expenseLines = $this->lines($this->sheet('IE'), 'B   EXPENDITURE', 'TOTAL EXPENDITURE', 'D', 'P');
        // Harvest and Project are repeated under expenditure as reporting lines; the rest is real expenditure.
        $expense = $expenseLines['TOTAL EXPENDITURE'][12] - $expenseLines['Harvest Proceeds'][12] - $expenseLines['Project Offering'][12];

        $confirmed = Transaction::where('status', 'Confirmed')->whereYear('transaction_date', 2026);
        $this->assertSame($income, $this->num((clone $confirmed)->where('category', 'Income')->sum('amount')));
        $this->assertSame($expense, $this->num((clone $confirmed)->where('category', 'Expense')->sum('amount')));
    }

    public function test_a_year_with_no_money_is_all_dashes_and_still_adds_up(): void
    {
        $this->money();
        $lines = $this->lines($this->sheet('IE', $this->book(2024)), 'A   INCOME', 'TOTAL INCOME', 'D', 'P');

        $this->assertSame(0, array_sum(array_map('array_sum', $lines)));
        $this->assertArrayHasKey('Unclassified', $lines);
    }

    // ── the rows and the weekly report ────────────────────────

    public function test_every_account_the_weekly_report_lists_has_a_row(): void
    {
        $weekly = config('weekly_report');
        $codes = collect($weekly['receipts'])->flatMap(fn ($line) => $line['codes'] ?? [])->unique()->values();
        $names = collect($weekly['receipts'])->flatMap(fn ($line) => $line['names'] ?? [])->unique()->values();
        $this->assertGreaterThan(20, $codes->count());

        foreach ($codes as $code) {
            $this->tx('Other', Account::where('code', $code)->exists() ? $code : null, '1.00');
        }
        $figures = (new FinanceFigures(2026))->build()['income'];
        // the single transaction with no account is the only thing left over, apart from codes the chart lacks
        $missing = $codes->reject(fn ($code) => Account::where('code', $code)->exists())->values()->all();
        $this->assertSame($missing, [], 'the test chart holds every code the weekly report lists');
        $this->assertSame(0, $figures['unclassified']['total']);
        $this->assertSame(['Seed Sowing'], $names->all());

        $byLabel = array_column($figures['rows'], 'accounts', 'label');
        $this->assertContains('4300', array_column($byLabel['Harvest Proceeds'], 'code'));
        $this->assertContains('4500', array_column($byLabel['Project Offering'], 'code'));
        $this->assertContains('4200', array_column($byLabel['Tithe'], 'code'));
    }

    public function test_every_expense_the_weekly_report_pays_has_a_row(): void
    {
        $codes = collect(config('weekly_report.payments'))->flatMap(fn ($line) => $line['codes'] ?? [])->unique();
        $names = collect(config('weekly_report.payments'))->flatMap(fn ($line) => $line['names'] ?? [])->unique();
        $ids = Account::where('type', 'Expense')->where(fn ($q) => $q->whereIn('code', $codes)->orWhereIn('name', $names))->pluck('code', 'id');
        $this->assertGreaterThanOrEqual(25, $ids->count());

        foreach ($ids as $code) {
            $this->tx('Expense', $code, '1.00', 'Expense');
        }

        $this->assertSame(0, (new FinanceFigures(2026))->build()['expense']['unclassified']['total']);
    }

    public function test_a_group_takes_its_own_postings_and_seed_sowing_is_found_by_name_wherever_it_sits(): void
    {
        $this->tx('Other', '4700', '5.00');        // posted to the group itself
        $this->tx('Seed', '4600', '7.00');         // a new install's Seed Sowing account, top level
        $this->tx('Seed', '4712', '9.00');         // the live chart's, under Other Income
        $rows = array_column((new FinanceFigures(2026))->build()['income']['rows'], 'total', 'label');

        // Seed Sowing is part of Others: the group's 5.00, the seed account found by name (7.00) and the live chart's (9.00)
        $this->assertSame(2100, $rows['Others']);
        $this->assertArrayNotHasKey('Seed Sowing', $rows);
    }

    public function test_every_expense_account_of_the_chart_lands_on_the_row_the_workbook_puts_it_on(): void
    {
        // The live chart's department accounts the seeder lacks (5316 is made in setUp)
        $this->account('5314', 'Children Ministry', 'Expense', '5100');
        $this->account('5315', 'Men Ministry', 'Expense', '5100');

        $expected = [
            'B1' => ['5201', '5202', '5203', '5204', '5205', '5206', '5207', '5208', '5301', '5303', '5304', '5305', '5306', '5307', '5309', '5310', '5311', '5312', '5316'],
            'B2' => ['5101', '5102', '5103', '5104', '5105', '5106', '5107', '5108', '5109', '5314', '5315'],
            'B3' => ['5302', '5308', '5313'],
        ];

        // the lists cover every posting expense account of the chart (5999 is the one account no row lists)
        $chart = Account::where('type', 'Expense')->where('is_group', false)->where('code', '!=', '5999')->pluck('code')->sort()->values()->all();
        $this->assertSame($chart, collect($expected)->flatten()->sort()->values()->all(), 'a chart account is missing from the test, or the test names one the chart lacks');

        foreach ($expected as $codes) {
            foreach ($codes as $code) {
                $this->tx('Expense', $code, '1.00', 'Expense');
            }
        }

        $expense = (new FinanceFigures(2026))->build()['expense'];
        foreach ($expected as $ref => $codes) {
            $row = collect($expense['rows'])->firstWhere('ref', $ref);
            $this->assertSame($codes, collect($row['accounts'])->pluck('code')->sort()->values()->all(), "{$ref} takes exactly these accounts");
            $this->assertSame(count($codes) * 100, $row['total'], "{$ref} total");
        }
        $this->assertSame(0, $expense['unclassified']['total'], 'nothing is left unclassified');
    }

    // ── the title and the route ───────────────────────────────

    public function test_the_title_is_the_church_name_and_the_weekly_report_headings(): void
    {
        config(['app.name' => 'Rhema Assembly of God']);
        $sheet = $this->sheet('IE');

        $this->assertSame(['Rhema Assembly of God', ...config('weekly_report.church_headings')],
            [$sheet->getCell('A1')->getValue(), $sheet->getCell('A2')->getValue(), $sheet->getCell('A3')->getValue()]);

        foreach ($this->book()->getAllSheets() as $each) {
            foreach ($each->toArray(null, true, false) as $cells) {
                foreach ($cells as $value) {
                    $this->assertDoesNotMatchRegularExpression('/GRACEWORLD|MAIN BRANCH/i', (string) $value);
                }
            }
        }

        config(['app.name' => 'Another Church']);
        $this->assertSame('Another Church', $this->sheet('IE', $this->book())->getCell('A1')->getValue());
    }

    private function downloaded(array $query): array
    {
        $response = $this->actingAs($this->admin)->get(route('finance.export', $query))->assertOk();
        $file = tempnam(sys_get_temp_dir(), 'fin');
        file_put_contents($file, $response->streamedContent());
        try {
            $book = IOFactory::load($file);
        } finally {
            unlink($file);
        }

        return [$response->headers->get('content-disposition'), $book->getSheetByName('IE')->getCell('A4')->getValue()];
    }

    public function test_the_route_sends_the_workbook_for_the_year_asked(): void
    {
        $this->money();
        [$disposition, $title] = $this->downloaded(['year' => '2026']);

        $this->assertStringContainsString('Rhema_Finance_2026.xlsx', $disposition);
        $this->assertStringContainsString('YEAR 2026', $title);
    }

    public function test_a_year_that_is_not_a_number_is_the_current_year(): void
    {
        $now = (string) now()->year;
        foreach (['abc', '', '20x6', '12.5', '99999', '1800', '2026 OR 1=1'] as $year) {
            [$disposition, $title] = $this->downloaded(['year' => $year]);
            $this->assertStringContainsString("Rhema_Finance_{$now}.xlsx", $disposition, "year={$year}");
            $this->assertStringContainsString("YEAR {$now}", $title);
        }
        [$disposition] = $this->downloaded(['year' => ['2020']]);
        $this->assertStringContainsString("Rhema_Finance_{$now}.xlsx", $disposition);
        [$disposition] = $this->downloaded([]);
        $this->assertStringContainsString("Rhema_Finance_{$now}.xlsx", $disposition);
    }

    public function test_the_route_still_needs_permission(): void
    {
        $this->actingAs(User::factory()->create())->get(route('finance.export'))->assertForbidden();
    }
}
