<?php

namespace Tests\Feature\Finance;

use App\Models\Account;
use App\Models\User;
use Database\Seeders\ChartOfAccountsSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The migration that adds the weekly report's receipt accounts and Bank Charges. */
class WeeklyReportAccountsTest extends TestCase
{
    use RefreshDatabase;

    /** code => [name, type, parent code] */
    private const EXPECTED = [
        '4409' => ['House of Praise A/G', 'Income', '4400'],
        '4410' => ['Maranatha A/G', 'Income', '4400'],
        '4411' => ['Exchange of Pulpit', 'Income', '4400'],
        '4412' => ['Donation Received', 'Income', '4400'],
        '4413' => ['Unknown Mobile Money', 'Income', '4400'],
        '4712' => ['Seed Sowing', 'Income', '4700'],
        '5316' => ['Bank Charges', 'Expense', '5300'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ChartOfAccountsSeeder::class);

        // As in the live chart: no 4600 "Seed Sowing" heading, and
        Account::where('code', '4600')->delete();
        // two later accounts took 5314 and 5315 under another group.
        foreach (['5314' => 'Children Ministry', '5315' => 'Men Ministry'] as $code => $name) {
            $this->account((string) $code, $name, 'Expense', '5100');
        }
    }

    private function account(string $code, string $name, string $type, string $parentCode): Account
    {
        return Account::create([
            'code' => $code, 'name' => $name, 'type' => $type, 'parent_id' => Account::where('code', $parentCode)->value('id'),
            'is_group' => false, 'is_active' => true, 'sort_order' => (int) $code,
        ]);
    }

    private function migrateAccounts(): void
    {
        (require database_path('migrations/2026_11_30_100000_add_weekly_report_accounts.php'))->up();
    }

    private function rows(): array
    {
        return DB::table('accounts')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    public function test_running_it_twice_creates_each_account_once(): void
    {
        $before = Account::count();

        $this->migrateAccounts();
        $afterOnce = $this->rows();
        $this->migrateAccounts();

        $this->assertSame($before + count(self::EXPECTED), Account::count());
        $this->assertSame($afterOnce, $this->rows());
        foreach (self::EXPECTED as $code => [$name]) {
            $this->assertSame(1, Account::where('code', (string) $code)->count(), "code {$code}");
            $this->assertSame(1, Account::where('name', $name)->count(), $name);
        }
    }

    public function test_each_account_has_the_right_type_and_parent_and_follows_its_siblings(): void
    {
        $lastSibling = Account::whereNotNull('parent_id')->get()->groupBy('parent_id')->map->max('sort_order');

        $this->migrateAccounts();

        foreach (self::EXPECTED as $code => [$name, $type, $parentCode]) {
            $account = Account::where('code', (string) $code)->sole();

            $this->assertSame([$name, $type, $parentCode], [$account->name, $account->type, $account->parent->code], "code {$code}");
            $this->assertTrue($account->is_active);
            $this->assertFalse($account->is_group);
            $this->assertGreaterThan($lastSibling[$account->parent_id], $account->sort_order);
        }

        $this->assertSame(
            ['4408', '4414', '4409', '4410', '4411', '4412', '4413'],   // 4414 Youth Ministry is in the seeded chart
            Account::where('code', '4400')->sole()->children->pluck('code')->slice(-7)->values()->all(),
        );
    }

    public function test_existing_accounts_are_unchanged(): void
    {
        $before = $this->rows();

        $this->migrateAccounts();

        $after = $this->rows();
        $this->assertSame($before, array_slice($after, 0, count($before)));
        $this->assertCount(count($before) + count(self::EXPECTED), $after);
    }

    public function test_a_code_that_already_exists_is_left_alone(): void
    {
        $taken = $this->account('4410', 'Something Else', 'Income', '4400')->fresh()->getAttributes();
        $before = Account::count();

        $this->migrateAccounts();

        $this->assertSame($taken, Account::where('code', '4410')->sole()->getAttributes());
        $this->assertSame(0, Account::where('name', 'Maranatha A/G')->count());
        $this->assertSame($before + count(self::EXPECTED) - 1, Account::count());
    }

    public function test_next_free_codes_skip_codes_in_use(): void
    {
        $this->account('4712', 'Added By Staff', 'Income', '4700');
        $this->account('5316', 'Also Added', 'Expense', '5100');

        $this->migrateAccounts();

        $this->assertSame('4713', Account::where('name', 'Seed Sowing')->where('parent_id', Account::where('code', '4700')->value('id'))->sole()->code);
        $this->assertSame('5317', Account::where('name', 'Bank Charges')->sole()->code);
    }

    public function test_an_empty_chart_is_left_empty(): void
    {
        Account::query()->delete();

        $this->migrateAccounts();

        $this->assertSame(0, Account::count());
    }

    public function test_the_accounts_are_offered_on_the_finance_entry_form_under_their_group(): void
    {
        $this->migrateAccounts();
        $this->seed(RolesAndPermissionsSeeder::class);

        $page = $this->actingAs(User::factory()->create()->assignRole('Super Admin'))
            ->get(route('finance.create'))->assertOk();

        // The form lists them once a type is chosen (EditPostToAccountByTypeTest); here, that
        // the dropdown has each one, under its heading.
        $offered = array_column($page->viewData('options'), 'group', 'label');
        foreach (self::EXPECTED as $code => [$name, , $parentCode]) {
            $this->assertArrayHasKey("{$code} — {$name}", $offered);
            $this->assertSame(Account::where('code', $parentCode)->value('name'), $offered["{$code} — {$name}"]);
        }
    }
}
