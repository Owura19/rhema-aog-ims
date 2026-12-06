<?php

namespace Tests\Feature\WeeklyReport;

use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TransactionLedger;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The Weekly Report screen (page 1). Made-up week: Monday 5 to Sunday 11 October 2026. */
class WeeklyReportScreenTest extends TestCase
{
    use RefreshDatabase;

    private const WEEK = ['from' => '2026-10-05', 'to' => '2026-10-11'];

    /** @var array<string, Account> by code */
    private array $a = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->account('1000', 'CURRENT ASSETS', 'Asset', null, true);
        foreach (['1100' => 'Cash on Hand', '1200' => 'Bank Account', '1523' => 'AKRB (51)'] as $code => $name) {
            $this->account((string) $code, $name, 'Asset', '1000');
        }
        foreach (['4101' => 'English Service', '4200' => 'Tithe', '4703' => 'Child Dedication'] as $code => $name) {
            $this->account((string) $code, $name, 'Income');
        }
        foreach (['5104' => 'Welfare', '5307' => 'Repairs'] as $code => $name) {
            $this->account((string) $code, $name, 'Expense');
        }
    }

    private function account(string $code, string $name, string $type, ?string $parent = null, bool $group = false): void
    {
        $this->a[$code] = Account::create([
            'code' => $code, 'name' => $name, 'type' => $type, 'parent_id' => $parent ? $this->a[$parent]->id : null,
            'is_group' => $group, 'is_active' => true, 'sort_order' => (int) $code,
        ]);
    }

    private function tx(string $code, string $amount, string $date = '2026-10-07', string $cash = '1523', array $more = []): Transaction
    {
        $category = $this->a[$code]->type === 'Expense' ? 'Expense' : 'Income';
        $tx = Transaction::create($more + [
            'type' => $category === 'Expense' ? 'Expense' : 'Other', 'category' => $category, 'account_id' => $this->a[$code]->id,
            'amount' => $amount, 'transaction_date' => $date, 'payment_method' => 'Cash', 'status' => 'Confirmed',
        ]);
        app(TransactionLedger::class)->repost($tx, $this->a[$cash]->id);

        return $tx;
    }

    private function userWith(string $role): User
    {
        return User::factory()->create()->assignRole($role);
    }

    private function open(array $query = self::WEEK, string $role = 'Finance Officer'): TestResponse
    {
        return $this->actingAs($this->userWith($role))->get(route('finance.weekly-report', $query));
    }

    /** The visible text of the page-1 card, one space between words. */
    private function page1(TestResponse $response): string
    {
        $html = $response->getContent();
        $start = strpos($html, 'id="weekly-returns"');
        $this->assertNotFalse($start);
        $html = substr($html, $start, strpos($html, '</table>', $start) - $start);

        return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags('<div ' . $html))));
    }

    public static function allowedRoles(): array
    {
        return ['Super Admin' => ['Super Admin'], 'Finance Officer' => ['Finance Officer'], 'Pastor' => ['Pastor'], 'Office Staff' => ['Office Staff']];
    }

    #[DataProvider('allowedRoles')]
    public function test_permitted_roles_can_open_it(string $role): void
    {
        $this->open(role: $role)->assertOk()->assertSee('STATEMENT OF WEEKLY RECEIPTS AND PAYMENTS');
        $this->actingAs($this->userWith($role))->get(route('finance.reports-hub'))->assertSee(route('finance.weekly-report'));
    }

    public function test_every_other_role_is_forbidden(): void
    {
        $others = \Spatie\Permission\Models\Role::whereNotIn('name', ['Super Admin', 'Finance Officer', 'Pastor', 'Office Staff'])->pluck('name');
        $this->assertContains('Pledge Officer', $others);

        foreach ($others as $role) {
            $this->open(role: $role)->assertForbidden();
            $this->actingAs($this->userWith($role))->get(route('finance.weekly-report.pdf', self::WEEK))->assertForbidden();
            $this->actingAs($this->userWith($role))->get(route('finance.reports-hub'))->assertDontSee(route('finance.weekly-report'));
        }
        $this->actingAs(User::factory()->create())->get(route('finance.weekly-report'))->assertForbidden();
    }

    public function test_guests_are_sent_to_login(): void
    {
        $this->get(route('finance.weekly-report'))->assertRedirect(route('login'));
    }

    public function test_office_staff_see_the_weekly_card_but_not_opening_balances(): void
    {
        $user = $this->userWith('Office Staff');

        $this->actingAs($user)->get(route('finance.reports-hub'))
            ->assertOk()->assertSee(route('finance.weekly-report'))->assertDontSee(route('finance.opening-balances'));
        $this->actingAs($user)->get(route('finance.weekly-report.pdf', self::WEEK))->assertOk();
        $this->actingAs($user)->get(route('finance.opening-balances'))->assertForbidden();
        $this->actingAs($user)->put(route('finance.opening-balances.update'), [])->assertForbidden();
    }

    public function test_office_staff_still_cannot_edit_or_delete_finance(): void
    {
        $staff = \Spatie\Permission\Models\Role::findByName('Office Staff', 'web');

        foreach (['edit finance', 'delete finance', 'edit vouchers', 'view reports'] as $permission) {
            $this->assertFalse($staff->hasPermissionTo($permission), $permission);
        }
        $this->assertFalse($staff->hasPermissionTo('manage settings'));
    }

    public function test_it_shows_the_lines_and_totals_of_the_week(): void
    {
        $this->tx('4200', '1234.50', '2026-10-05');
        $this->tx('4101', '200.00', '2026-10-11', '1100');
        $this->tx('4703', '15.25');
        $this->tx('5307', '300.75');
        $this->tx('5104', '40.00');
        $this->tx('4200', '999.00', '2026-10-12');   // next week

        $response = $this->open()->assertOk();

        $this->assertSame(
            'ASSEMBLIES OF GOD, GHANA RHEMA ASSEMBLY, ATONSU CENTRAL STATEMENT OF WEEKLY RECEIPTS AND PAYMENTS '
            . 'For the week ending 11th October, 2026 NOTES GHS '
            . 'RECEIPTS Tithes N1 1,234.50 Main Offertory N2 200.00 Child Dedication N3 15.25 TOTAL RECEIPTS 1,449.75 '
            . 'PAYMENTS Repairs & Maintenance N4 300.75 Welfare N5 40.00 TOTAL PAYMENTS 340.75 '
            . 'CASH & CASH EQUIVALENT 1,109.00',
            trim(preg_replace('/^id="weekly-returns">\s*/', '', $this->page1($response))),
        );
        $response->assertDontSee('data-check=', false)->assertDontSee('Please check these entries');
    }

    public function test_an_empty_week_shows_zero_totals(): void
    {
        $text = $this->page1($this->open()->assertOk());

        $this->assertStringContainsString('No receipts in this period. TOTAL RECEIPTS 0.00', $text);
        $this->assertStringContainsString('No payments in this period. TOTAL PAYMENTS 0.00 CASH & CASH EQUIVALENT 0.00', $text);
    }

    public function test_payments_above_receipts_show_a_negative_balance(): void
    {
        $this->tx('5307', '50.00');

        $this->assertStringContainsString('CASH & CASH EQUIVALENT -50.00', $this->page1($this->open()));
    }

    public function test_each_check_is_listed_before_the_report_and_does_not_block_it(): void
    {
        $missing = Transaction::create([
            'type' => 'Tithe', 'category' => 'Income', 'account_id' => $this->a['4200']->id, 'amount' => '7.00',
            'transaction_date' => '2026-10-06', 'payment_method' => 'Cash', 'status' => 'Confirmed',
        ]);
        $onExpense = $this->tx('5104', '20.00', more: ['category' => 'Income', 'type' => 'Other']);
        $onIncome = $this->tx('4200', '12.00', more: ['category' => 'Expense', 'type' => 'Expense']);
        $outside = $this->tx('4200', '33.00', cash: '1200');

        $response = $this->open()->assertOk()->assertSeeInOrder([
            'Please check these entries before printing.',
            'Entries with no ledger posting (1)', route('finance.show', $missing), $missing->reference,
            'Income recorded on expense accounts (1)', route('finance.show', $onExpense), '5104 — Welfare',
            'Payments recorded on income accounts (1)', route('finance.show', $onIncome), '4200 — Tithe',
            'Money in accounts outside the church', '1200 — Bank Account', route('finance.show', $outside), '33.00',
            'STATEMENT OF WEEKLY RECEIPTS AND PAYMENTS', 'TOTAL RECEIPTS', 'CASH &amp; CASH EQUIVALENT',
        ], false);

        foreach (['no_ledger_entry', 'income_on_expense_account', 'payments_on_income_account', 'outside_accounts'] as $check) {
            $response->assertSee('data-check="' . $check . '"', false);
        }
    }

    public function test_only_the_checks_that_found_something_are_shown(): void
    {
        $this->tx('4200', '33.00', cash: '1200');

        $this->open()->assertSee('data-check="outside_accounts"', false)
            ->assertDontSee('data-check="no_ledger_entry"', false)
            ->assertDontSee('data-check="income_on_expense_account"', false)
            ->assertDontSee('data-check="payments_on_income_account"', false);
    }

    /** today => [last week, last two weeks] */
    public static function todays(): array
    {
        return [
            'a Monday'           => ['2026-11-30', ['2026-11-23', '2026-11-29'], ['2026-11-16', '2026-11-29']],
            'midweek'            => ['2026-10-14', ['2026-10-05', '2026-10-11'], ['2026-09-28', '2026-10-11']],
            'a Sunday'           => ['2026-10-18', ['2026-10-05', '2026-10-11'], ['2026-09-28', '2026-10-11']],
            'across a new year'  => ['2027-01-06', ['2026-12-28', '2027-01-03'], ['2026-12-21', '2027-01-03']],
        ];
    }

    #[DataProvider('todays')]
    public function test_the_shortcuts_pick_whole_weeks_monday_to_sunday(string $today, array $lastWeek, array $lastTwo): void
    {
        Carbon::setTestNow("{$today} 15:00:00");
        $user = $this->userWith('Finance Officer');

        $page = $this->actingAs($user)->get(route('finance.weekly-report'))->assertOk();

        $this->assertSame(['Last week' => $lastWeek, 'Last two weeks' => $lastTwo], $page->viewData('periods'));
        $this->assertSame($lastWeek, [$page->viewData('from'), $page->viewData('to')]);   // the default
        foreach ([$lastWeek, $lastTwo] as [$from, $to]) {
            $page->assertSee(e(route('finance.weekly-report', ['from' => $from, 'to' => $to])), false);
            $this->assertSame([1, 0], [Carbon::parse($from)->dayOfWeek, Carbon::parse($to)->dayOfWeek]);
        }

        $two = $this->actingAs($user)->get(route('finance.weekly-report', ['from' => $lastTwo[0], 'to' => $lastTwo[1]]))->assertOk();
        $two->assertSee('For the two weeks ending');
    }

    public function test_the_title_follows_the_dates_until_it_is_typed_over(): void
    {
        $this->assertSame('For the week ending 18th January, 2026', $this->open(['from' => '2026-01-12', 'to' => '2026-01-18'])->viewData('title'));
        $this->assertSame('For the two weeks ending 1st February, 2026', $this->open(['from' => '2026-01-19', 'to' => '2026-02-01'])->viewData('title'));
        $this->assertSame('For the period 1st January, 2026 to 31st January, 2026', $this->open(['from' => '2026-01-01', 'to' => '2026-01-31'])->viewData('title'));

        // The dates changed and the suggested title was left alone: it is suggested again.
        $old = 'For the week ending 4th October, 2026';
        $this->assertSame('For the week ending 11th October, 2026', $this->open(self::WEEK + ['title' => $old, 'auto_title' => $old])->viewData('title'));
        $this->assertSame('For the week ending 11th October, 2026', $this->open(self::WEEK + ['title' => '', 'auto_title' => $old])->viewData('title'));

        $this->open(self::WEEK + ['title' => 'For the 2nd week of October <b>', 'auto_title' => $old])
            ->assertSee('For the 2nd week of October &lt;b&gt;', false)->assertDontSee('October <b>', false);
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function badDates(): array
    {
        return [
            'backwards'   => [['from' => '2026-10-11', 'to' => '2026-10-05'], 'to'],
            'only From'   => [['from' => '2026-10-05'], 'to'],
            'only To'     => [['to' => '2026-10-05'], 'from'],
            'not a date'  => [['from' => 'yesterday', 'to' => '2026-10-05'], 'from'],
        ];
    }

    #[DataProvider('badDates')]
    public function test_bad_dates_are_explained_not_reported(array $query, string $field): void
    {
        $this->open($query)->assertRedirect(route('finance.weekly-report'))->assertSessionHasErrors($field);

        $this->followingRedirects()->actingAs($this->userWith('Finance Officer'))
            ->get(route('finance.weekly-report', $query))->assertOk()->assertSee('alert-danger', false);
    }

    public function test_a_chart_without_the_cash_group_shows_a_message_not_an_error(): void
    {
        Account::query()->delete();

        $this->open()->assertOk()->assertSee('The cash and bank group (account 1000) does not exist.')->assertDontSee('id="weekly-returns"', false);
    }

    public function test_opening_it_changes_no_data(): void
    {
        $this->tx('4200', '100.00');
        $counts = fn () => array_map(fn ($t) => \Illuminate\Support\Facades\DB::table($t)->count(), ['transactions', 'journal_entries', 'journal_lines', 'accounts']);
        $before = $counts();

        $this->open()->assertOk();

        $this->assertSame($before, $counts());
    }
}
