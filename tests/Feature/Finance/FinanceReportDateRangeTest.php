<?php

namespace Tests\Feature\Finance;

use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The Finance Report page: Year/Month as before, plus a From/To date range that overrides them. */
class FinanceReportDateRangeTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = User::factory()->create()->assignRole('Super Admin');

        $this->tx('Tithe', 'Income', '100.00', '2026-08-01');     // first day of August
        $this->tx('Offering', 'Income', '50.00', '2026-08-15');
        $this->tx('Expense', 'Expense', '30.00', '2026-08-31'); // last day of August
        $this->tx('Tithe', 'Income', '200.00', '2026-09-01');
        $this->tx('Expense', 'Expense', '70.00', '2026-09-10');
        $this->tx('Tithe', 'Income', '1000.00', '2026-07-31');    // the day before August
        $this->tx('Tithe', 'Income', '5.00', '2025-08-10');       // another year
        $this->tx('Tithe', 'Income', '999.00', '2026-08-20', 'Pending');
        $this->tx('Expense', 'Expense', '888.00', '2026-08-20', 'Cancelled');
    }

    private function tx(string $type, string $category, string $amount, string $date, string $status = 'Confirmed'): void
    {
        Transaction::create([
            'type' => $type, 'category' => $category, 'amount' => $amount, 'transaction_date' => $date,
            'payment_method' => 'Cash', 'status' => $status,
        ]);
    }

    private function page(array $query): TestResponse
    {
        return $this->actingAs($this->admin)->get(route('finance.report', $query))->assertOk();
    }

    /** @return array{income: float, expense: float, balance: float, types: array, months: array} */
    private function figures(TestResponse $response): array
    {
        $data = $response->viewData('byType');

        return [
            'income'  => (float) $response->viewData('income'),
            'expense' => (float) $response->viewData('expense'),
            'balance' => (float) $response->viewData('balance'),
            'types'   => $data->sortBy(fn ($r) => $r->category . $r->type)->mapWithKeys(fn ($r) => [$r->category . ' ' . $r->type => (float) $r->total])->all(),
            'months'  => collect($response->viewData('monthRows'))->mapWithKeys(fn ($r) => [$r['label'] => [(float) $r['income'], (float) $r['expense']]])->all(),
        ];
    }

    public function test_a_range_inside_one_month(): void
    {
        $response = $this->page(['date_from' => '2026-08-10', 'date_to' => '2026-08-20']);

        $this->assertSame([
            'income' => 50.0, 'expense' => 0.0, 'balance' => 50.0,
            'types' => ['Income Offering' => 50.0],
            'months' => ['August 2026' => [50.0, 0.0]],
        ], $this->figures($response));
        $response->assertSee('10 Aug 2026 to 20 Aug 2026');
    }

    public function test_a_range_across_two_months(): void
    {
        $response = $this->page(['date_from' => '2026-08-15', 'date_to' => '2026-09-05']);

        $this->assertSame([
            'income' => 250.0, 'expense' => 30.0, 'balance' => 220.0,
            'types' => ['Expense Expense' => 30.0, 'Income Offering' => 50.0, 'Income Tithe' => 200.0],
            'months' => ['August 2026' => [50.0, 30.0], 'September 2026' => [200.0, 0.0]],
        ], $this->figures($response));
    }

    public function test_both_end_dates_are_included_and_the_days_outside_are_not(): void
    {
        $august = $this->figures($this->page(['date_from' => '2026-08-01', 'date_to' => '2026-08-31']));

        $this->assertSame(150.0, $august['income']);     // 1 Aug and 15 Aug; not 31 Jul, not 1 Sep
        $this->assertSame(30.0, $august['expense']);     // 31 Aug
        $this->assertSame(['August 2026' => [150.0, 30.0]], $august['months']);

        $oneDay = $this->figures($this->page(['date_from' => '2026-08-31', 'date_to' => '2026-08-31']));
        $this->assertSame([0.0, 30.0], [$oneDay['income'], $oneDay['expense']]);

        $this->page(['date_from' => '2026-08-01', 'date_to' => '2026-08-31'])->assertSee('01 Aug 2026 to 31 Aug 2026');
    }

    public function test_from_only(): void
    {
        $response = $this->page(['date_from' => '2026-09-01']);

        $this->assertSame([
            'income' => 200.0, 'expense' => 70.0, 'balance' => 130.0,
            'types' => ['Expense Expense' => 70.0, 'Income Tithe' => 200.0],
            'months' => ['September 2026' => [200.0, 70.0]],
        ], $this->figures($response));
        $response->assertSee('From 01 Sep 2026');
    }

    public function test_to_only(): void
    {
        $response = $this->page(['date_to' => '2026-07-31']);

        $this->assertSame([
            'income' => 1005.0, 'expense' => 0.0, 'balance' => 1005.0,
            'types' => ['Income Tithe' => 1005.0],
            'months' => ['August 2025' => [5.0, 0.0], 'July 2026' => [1000.0, 0.0]],
        ], $this->figures($response));
        $response->assertSee('Up to 31 Jul 2026');
    }

    public function test_the_range_overrides_year_and_month(): void
    {
        $withYear = $this->figures($this->page(['year' => 2025, 'month' => 3, 'date_from' => '2026-09-01', 'date_to' => '2026-09-30']));
        $plain = $this->figures($this->page(['date_from' => '2026-09-01', 'date_to' => '2026-09-30']));

        $this->assertSame($plain, $withYear);
        $this->assertSame(130.0, $plain['balance']);
    }

    public function test_from_later_than_to_gives_a_message_and_no_figures(): void
    {
        $response = $this->page(['date_from' => '2026-09-30', 'date_to' => '2026-08-01']);

        $response->assertSee('The From date must not be later than the To date.');
        $this->assertSame(['income' => 0.0, 'expense' => 0.0, 'balance' => 0.0, 'types' => [], 'months' => []], $this->figures($response));
        $this->assertCount(0, $response->viewData('topGivers'));
    }

    public function test_a_date_that_is_not_a_date_gives_a_message(): void
    {
        $this->page(['date_from' => '2026-02-31'])->assertSee('The From date is not a valid date.');
        $this->page(['date_to' => 'tomorrow'])->assertSee('The To date is not a valid date.');
    }

    public function test_only_confirmed_transactions_count(): void
    {
        $range = $this->figures($this->page(['date_from' => '2026-08-01', 'date_to' => '2026-08-31']));
        $month = $this->figures($this->page(['year' => 2026, 'month' => 8]));

        $this->assertSame(150.0, $range['income']);   // not the 999 pending
        $this->assertSame(30.0, $range['expense']);   // not the 888 cancelled
        $this->assertSame($range['income'], $month['income']);
        $this->assertSame($range['expense'], $month['expense']);
    }

    public function test_year_and_month_alone_work_as_before(): void
    {
        $month = $this->figures($this->page(['year' => 2026, 'month' => 9]));
        $this->assertSame([
            'income' => 200.0, 'expense' => 70.0, 'balance' => 130.0,
            'types' => ['Expense Expense' => 70.0, 'Income Tithe' => 200.0],
            // the monthly breakdown still lists the whole year, not only the chosen month
            'months' => ['July' => [1000.0, 0.0], 'August' => [150.0, 30.0], 'September' => [200.0, 70.0]],
        ], $month);

        $year = $this->figures($this->page(['year' => 2026]));
        $this->assertSame(1350.0, $year['income']);
        $this->assertSame(100.0, $year['expense']);
        $this->assertSame(1250.0, $year['balance']);

        $this->page(['year' => 2026, 'month' => 9])->assertSee('September 2026')->assertDontSee('Full Year 2026');
        $this->page(['year' => 2026])->assertSee('Full Year 2026');
    }

    public function test_the_date_fields_are_on_the_page_and_keep_their_values(): void
    {
        $this->page(['date_from' => '2026-08-01', 'date_to' => '2026-08-31'])
            ->assertSee('name="date_from" value="2026-08-01"', false)
            ->assertSee('name="date_to" value="2026-08-31"', false);
        $this->page([])->assertSee('name="date_from"', false)->assertDontSee('whole year');
    }

    #[DataProvider('ranges')]
    public function test_excel_stays_a_yearly_export_with_a_note_when_a_range_is_set(array $query, bool $note): void
    {
        $response = $this->page($query)->assertSee(route('finance.export', ['year' => 2026]), false);

        $note ? $response->assertSee('The Excel export is for the whole year (2026)') : $response->assertDontSee('The Excel export is for the whole year');
    }

    public static function ranges(): array
    {
        return [
            'range with year' => [['year' => 2026, 'date_from' => '2026-08-01', 'date_to' => '2026-08-31'], true],
            'from only'       => [['year' => 2026, 'date_from' => '2026-08-01'], true],
            'no range'        => [['year' => 2026], false],
        ];
    }

    public function test_the_permission_is_kept(): void
    {
        $this->actingAs(User::factory()->create())->get(route('finance.report'))->assertForbidden();
        auth()->logout();
        $this->get(route('finance.report'))->assertRedirect(route('login'));
    }
}
