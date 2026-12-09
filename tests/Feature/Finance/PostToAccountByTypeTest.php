<?php

namespace Tests\Feature\Finance;

use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\Loan;
use App\Models\LoanRepayment;
use App\Models\Member;
use App\Models\PledgePayment;
use App\Models\SmsLog;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Loans\LoanService;
use App\Services\TransactionLedger;
use App\Support\PostingAccounts;
use Database\Seeders\ChartOfAccountsSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** "Post to Account" offers and accepts only the accounts of the chosen transaction type. */
class PostToAccountByTypeTest extends TestCase
{
    use RefreshDatabase;

    private const NEW_TYPES = ['Revival/Retreat/Seminar' => '4706', 'Departments' => '4414', 'Unknown MOMO' => '4413', 'Fund Raising' => '4702', 'All Night' => '4704'];

    private User $admin;
    private Member $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-02 12:00:00'));
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(ChartOfAccountsSeeder::class);
        $this->admin = User::factory()->create()->assignRole('Super Admin');

        // the accounts the live chart has that the seeded one does not
        foreach (['4409' => 'House of Praise A/G', '4410' => 'Maranatha A/G', '4411' => 'Exchange of Pulpit', '4412' => 'Donation Received', '4413' => 'Unknown Mobile Money'] as $code => $name) {
            $this->account((string) $code, $name, 'Income', '4400');
        }
        $this->account('4712', 'Seed Sowing', 'Income', '4700');
        $this->account('1000', 'CURRENT ASSETS', 'Asset', null, true);
        $this->account('1100', 'Cash on Hand', 'Asset', '1000');
        $this->account('1410', 'Computers', 'Asset');
        $this->account('2100', 'Loans Payable', 'Liability');
        $this->account('3000', 'EQUITY', 'Equity', null, true);

        $this->member = Member::create(['first_name' => 'Ama', 'last_name' => 'Mensah', 'phone' => '0241234567']);
    }

    private function account(string $code, string $name, string $type, ?string $parent = null, bool $group = false): Account
    {
        return Account::create(['code' => $code, 'name' => $name, 'type' => $type, 'is_group' => $group, 'is_active' => true,
            'parent_id' => $parent ? $this->id($parent) : null, 'sort_order' => (int) $code]);
    }

    private function id(string $code): int
    {
        return (int) Account::where('code', $code)->sole()->id;
    }

    private function form(string $type, string $code, array $more = []): array
    {
        return $more + [
            'type' => $type, 'category' => $type === 'Expense' ? 'Expense' : 'Income', 'account_id' => $this->id($code),
            'cash_account_id' => $this->id('1100'), 'amount' => '100.00', 'member_id' => $this->member->id,
            'transaction_date' => '2026-12-02', 'payment_method' => 'Cash', 'status' => 'Confirmed',
        ];
    }

    private function store(array $form): TestResponse
    {
        return $this->actingAs($this->admin)->from(route('finance.create'))->post(route('finance.store'), $form);
    }

    private function record(string $type, string $code, array $more = []): Transaction
    {
        $this->store($this->form($type, $code, $more))->assertSessionHasNoErrors()->assertRedirect();

        return Transaction::latest('id')->firstOrFail();
    }

    private function update(Transaction $transaction, array $changes): TestResponse
    {
        $t = $transaction->fresh();

        return $this->actingAs($this->admin)->from(route('finance.edit', $t))->put(route('finance.update', $t), $changes + [
            'type' => $t->type, 'category' => $t->category, 'account_id' => $t->account_id, 'cash_account_id' => $this->id('1100'),
            'amount' => (string) $t->amount, 'member_id' => $t->member_id, 'transaction_date' => $t->transaction_date->toDateString(),
            'payment_method' => $t->payment_method, 'status' => $t->status, 'description' => $t->description,
        ]);
    }

    /** A record as it already exists, whatever the form allows today. */
    private function existing(string $type, string $code): Transaction
    {
        $t = Transaction::create(['type' => $type, 'category' => 'Income', 'account_id' => $this->id($code), 'amount' => 100,
            'member_id' => $this->member->id, 'transaction_date' => '2026-12-01', 'payment_method' => 'Cash', 'status' => 'Confirmed']);
        app(TransactionLedger::class)->repost($t, $this->id('1100'));

        return $t;
    }

    private function dom(string $url): DOMXPath
    {
        $html = $this->actingAs($this->admin)->get($url)->assertOk()->getContent();
        $document = new DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>' . $html);
        libxml_clear_errors();

        return new DOMXPath($document);
    }

    /** @return list<string> the account codes the dropdown holds, sorted */
    private function offered(DOMXPath $page): array
    {
        $codes = [];
        foreach ($page->query("//select[@name='account_id']//option[@value!='']") as $option) {
            $codes[] = strtok(trim($option->textContent), ' ');
        }
        sort($codes);

        return $codes;
    }

    private function chosen(DOMXPath $page): ?string
    {
        $option = $page->query("//select[@name='account_id']//option[@selected]")->item(0);

        return $option ? strtok(trim($option->textContent), ' ') : null;
    }

    /** The create page as it comes back after a failed save with this type chosen. */
    private function createPage(array $old): DOMXPath
    {
        $this->withSession(['_old_input' => $old]);

        return $this->dom(route('finance.create'));
    }

    /** What the page's script is given: type => account codes, in the page's JSON. */
    private function scriptLists(string $url): array
    {
        $html = $this->actingAs($this->admin)->get($url)->assertOk()->getContent();
        $this->assertSame(1, preg_match('~const byType\s*=\s*(\{.*?\});\n~s', $html, $m));
        $codes = Account::pluck('code', 'id');

        return array_map(function (array $ids) use ($codes) {
            $list = array_map(fn ($id) => $codes[$id], $ids);
            sort($list);

            return $list;
        }, json_decode($m[1], true));
    }

    public static function types(): array
    {
        $departments = ['4401', '4402', '4403', '4404', '4405', '4406', '4407', '4408', '4409', '4410', '4411', '4414', '4710'];

        return [
            'Tithe'                   => ['Tithe', ['4200']],
            'Offering'                => ['Offering', ['4101', '4102', '4103', '4104', '4105']],
            'Project Offering'        => ['Project Offering', ['4500']],
            'Harvest'                 => ['Harvest', ['4300']],
            'Seed'                    => ['Seed', ['4712']],
            'Donation'                => ['Donation', ['4412']],
            'Revival/Retreat/Seminar' => ['Revival/Retreat/Seminar', ['4706']],
            'Departments'             => ['Departments', $departments],
            'Unknown MOMO'            => ['Unknown MOMO', ['4413']],
            'Fund Raising'            => ['Fund Raising', ['4702']],
            'All Night'               => ['All Night', ['4704']],
            'Other'                   => ['Other', ['4700', '4701', '4703', '4705', '4707', '4708', '4709', '4711']],
        ];
    }

    #[DataProvider('types')]
    public function test_each_type_shows_only_its_accounts_and_chooses_a_lone_one(string $type, array $codes): void
    {
        $page = $this->createPage(['type' => $type]);

        $this->assertSame($codes, $this->offered($page));
        $this->assertSame(count($codes) === 1 ? $codes[0] : null, $this->chosen($page));
        $this->assertSame($codes, $this->scriptLists(route('finance.create'))[$type]);
    }

    public function test_expense_takes_every_active_postable_expense_account(): void
    {
        $this->account('5400', 'A heading', 'Expense', null, true);
        $this->account('5401', 'Closed', 'Expense', '5400')->update(['is_active' => false]);

        $codes = Account::where('type', 'Expense')->where('is_group', false)->where('is_active', true)->orderBy('code')->pluck('code')->all();
        $this->assertNotContains('5401', $codes);

        $this->assertSame($codes, $this->offered($this->createPage(['type' => 'Expense', 'category' => 'Expense'])));
    }

    public function test_pledge_is_no_longer_a_type_for_new_transactions(): void
    {
        // Pledge payments are Harvest now: the type is neither offered nor accepted for new money.
        $this->assertArrayNotHasKey('Pledge', $this->scriptLists(route('finance.create')));
        $this->store($this->form('Pledge', '4101'))->assertSessionHasErrors('type');
        $this->assertSame(0, Transaction::where('type', 'Pledge')->count());
    }

    public function test_the_list_is_empty_until_a_type_is_chosen(): void
    {
        $page = $this->dom(route('finance.create'));

        $options = $page->query("//select[@name='account_id']//option");
        $this->assertSame([1, 'Choose a transaction type first', ''], [$options->length, trim($options->item(0)->textContent), $options->item(0)->getAttribute('value')]);
    }

    public function test_the_type_list_for_new_transactions(): void
    {
        $page = $this->dom(route('finance.create'));

        $this->assertSame(
            ['', 'Tithe', 'Offering', 'Project Offering', 'Harvest', 'Seed', 'Donation', 'Expense', 'Other',
                'Revival/Retreat/Seminar', 'Departments', 'Unknown MOMO', 'Fund Raising', 'All Night'],
            array_map(fn ($o) => $o->getAttribute('value'), iterator_to_array($page->query("//select[@name='type']/option"))),
        );
        $this->store($this->form('First Fruit', '4300'))->assertSessionHasErrors('type');
        $this->assertSame(0, Transaction::count());
    }

    public static function outside(): array
    {
        return [
            'tithe to harvest'          => ['Tithe', '4300', []],
            'offering to a department'  => ['Offering', '4401', []],
            'departments to offering'   => ['Departments', '4101', []],
            'new type to other income'  => ['All Night', '4700', []],
            'harvest to tithe'          => ['Harvest', '4200', []],
            'expense to income'         => ['Expense', '4200', []],
            'income type to an expense' => ['Seed', '5201', []],
            'a type to an asset'        => ['Tithe', '1410', []],
            'asset category, income'    => ['Tithe', '4300', ['category' => 'Asset', 'direction' => 'in']],
            'liability, asset account'  => ['Other', '1410', ['category' => 'Liability', 'direction' => 'in']],
        ];
    }

    #[DataProvider('outside')]
    public function test_the_server_refuses_an_account_outside_the_types_list(string $type, string $code, array $more): void
    {
        $harvest = $type === 'Harvest' ? ['harvest_id' => \App\Models\Harvest::create(['name' => 'H', 'year' => 2026, 'target_amount' => 1, 'status' => 'Active'])->id] : [];

        $this->store($this->form($type, $code, $more + $harvest))->assertRedirect(route('finance.create'))->assertSessionHasErrors('account_id');

        $this->assertStringContainsString('Nothing was saved.', session('errors')->first('account_id'));
        $this->assertSame([0, 0, 0], [Transaction::count(), JournalEntry::count(), SmsLog::count()]);
    }

    public function test_asset_and_liability_entries_still_post_to_accounts_of_that_kind(): void
    {
        $this->record('Expense', '1410', ['category' => 'Asset', 'direction' => 'out']);
        $this->record('Other', '2100', ['category' => 'Liability', 'direction' => 'in']);

        $assets = Account::where('type', 'Asset')->where('is_group', false)->orderBy('code')->pluck('code')->all();
        $this->assertSame($assets, $this->offered($this->createPage(['type' => 'Expense', 'category' => 'Asset'])));
        $this->assertSame(['2100'], $this->offered($this->createPage(['type' => 'Other', 'category' => 'Liability'])));
    }

    public function test_the_new_types_post_to_their_account_and_send_no_text_and_touch_no_loan_or_pledge(): void
    {
        $service = app(LoanService::class);
        $service->create([
            'lender' => 'CU', 'liability_account_id' => $this->id('2100'), 'opening_balance' => 1000, 'opening_date' => '2026-01-01',
            'opening_counter_account_id' => $service->openingEquityAccount()->id, 'repayment_start_date' => '2026-01-01',
            'counted_types' => Loan::DEFAULT_TYPES, 'repayment_source' => Loan::SOURCE_RECEIVED,
        ], $this->admin->id);

        foreach (self::NEW_TYPES as $type => $code) {
            $t = $this->record($type, $code);

            $this->assertSame($type, $t->fresh()->type);
            $this->assertSame('Income', $t->category);
            $lines = JournalEntry::where('source_type', 'transaction')->where('source_id', $t->id)->sole()->lines;
            $this->assertSame([$this->id('1100'), $this->id($code)], [
                (int) $lines->first(fn ($l) => $l->debit > 0)->account_id, (int) $lines->first(fn ($l) => $l->credit > 0)->account_id,
            ], $type);
            $this->update($t, ['amount' => '150.00'])->assertSessionHasNoErrors();
        }

        $this->assertSame([0, 0, 0], [SmsLog::count(), LoanRepayment::count(), PledgePayment::count()]);
        // a text does go out for a type that has one, so the silence above means something
        $this->record('Tithe', '4200');
        $this->assertSame(1, SmsLog::count());
    }

    public function test_the_edit_page_filters_by_type_and_keeps_the_current_account(): void
    {
        $t = $this->existing('Tithe', '4300');   // outside the Tithe list

        $page = $this->dom(route('finance.edit', $t));

        $this->assertSame(['4200', '4300'], $this->offered($page));
        $this->assertSame('4300', $this->chosen($page));
        $this->update($t, ['description' => 'A note'])->assertSessionHasNoErrors();
        $this->assertSame($this->id('4300'), (int) $t->fresh()->account_id);
    }

    public function test_an_edit_may_move_to_the_types_account_but_not_outside_it(): void
    {
        $t = $this->existing('Tithe', '4300');

        $this->update($t, ['account_id' => $this->id('4101')])->assertSessionHasErrors(['account_id' => '4101 — Executive (English) Service is not an account for Tithe. Nothing was saved.']);
        $this->assertSame($this->id('4300'), (int) $t->fresh()->account_id);

        $this->update($t, ['account_id' => $this->id('4200')])->assertSessionHasNoErrors();
        $this->assertSame($this->id('4200'), (int) $t->fresh()->account_id);
        $this->assertSame(0, SmsLog::count());
    }

    public function test_an_edit_that_changes_the_type_is_judged_by_the_new_type(): void
    {
        $t = $this->existing('Offering', '4401');

        $this->update($t, ['type' => 'Departments', 'account_id' => $this->id('4101')])->assertSessionHasErrors('account_id');
        $this->update($t, ['type' => 'Departments', 'account_id' => $this->id('4402')])->assertSessionHasNoErrors();

        $this->assertSame(['Departments', $this->id('4402')], [$t->fresh()->type, (int) $t->fresh()->account_id]);
    }

    public function test_an_existing_first_fruit_transaction_still_opens_and_saves(): void
    {
        $t = $this->existing('First Fruit', '4300');

        $page = $this->dom(route('finance.edit', $t));
        $this->assertSame(1, $page->query("//select[@name='type']/option[@value='First Fruit' and @selected]")->length);
        $this->assertSame('4300', $this->chosen($page));
        $this->assertSame(Account::whereIn('type', ['Income', 'Expense'])->orderBy('code')->pluck('code')->all(), $this->offered($page));
        $this->actingAs($this->admin)->get(route('finance.show', $t))->assertOk()->assertSee('First Fruit');

        $this->update($t, ['amount' => '120.00', 'account_id' => $this->id('4101')])->assertSessionHasNoErrors();
        $this->assertSame(['First Fruit', '120.00', $this->id('4101')], [$t->fresh()->type, (string) $t->fresh()->amount, (int) $t->fresh()->account_id]);
        $this->assertSame(0, SmsLog::count());

        // other records are not offered it
        $other = $this->existing('Tithe', '4200');
        $this->assertSame(0, $this->dom(route('finance.edit', $other))->query("//select[@name='type']/option[@value='First Fruit']")->length);
        $this->update($other, ['type' => 'First Fruit'])->assertSessionHasErrors('type');
    }

    public function test_the_list_page_filters_by_the_new_types_and_still_by_first_fruit(): void
    {
        $made = ['First Fruit' => $this->existing('First Fruit', '4300')->id];
        foreach (self::NEW_TYPES as $type => $code) {
            $made[$type] = $this->existing($type, $code)->id;
        }

        $options = $this->dom(route('finance.index'))->query("//select[@name='type']/option");
        $this->assertSame(
            ['', 'Tithe', 'Offering', 'First Fruit', 'Seed', 'Harvest', 'Donation', 'Expense', 'Other', ...array_keys(self::NEW_TYPES)],
            array_map(fn ($o) => $o->getAttribute('value'), iterator_to_array($options)),
        );

        foreach ($made as $type => $id) {
            $page = $this->actingAs($this->admin)->get(route('finance.index', ['type' => $type]))->assertOk();
            $this->assertSame([$id], $page->viewData('transactions')->pluck('id')->all(), $type);
        }
    }

    private function youth(): void
    {
        (require database_path('migrations/2026_12_02_100000_add_youth_ministry_account.php'))->up();
    }

    private function accountRows(): array
    {
        return DB::table('accounts')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    public function test_the_migration_adds_youth_ministry_once(): void
    {
        Account::where('code', '4414')->delete();
        $before = Account::count();

        $this->youth();
        $once = $this->accountRows();
        $this->youth();

        $this->assertSame($once, $this->accountRows());
        $this->assertSame($before + 1, Account::count());
        $account = Account::where('code', '4414')->sole();
        $this->assertSame(['Youth Ministry', 'Income', '4400', false, true],
            [$account->name, $account->type, $account->parent->code, $account->is_group, $account->is_active]);
    }

    public function test_the_migration_leaves_an_existing_4414_or_an_empty_chart_alone(): void
    {
        Account::where('code', '4414')->sole()->update(['name' => 'Something Else']);
        $before = $this->accountRows();

        $this->youth();
        $this->assertSame($before, $this->accountRows());

        Account::query()->delete();
        $this->youth();
        $this->assertSame(0, Account::count());
    }

    public function test_every_listed_code_exists_and_the_database_holds_every_type(): void
    {
        foreach (collect(config('finance_types.accounts'))->flatten() as $code) {
            $this->assertSame(1, Account::where('code', $code)->count(), $code);
        }
        $enum = DB::selectOne("SHOW COLUMNS FROM transactions LIKE 'type'")->Type;
        foreach (PostingAccounts::types() as $type) {
            $this->assertStringContainsString("'{$type}'", $enum);
            $this->assertContains($type, [...\App\Http\Controllers\Api\V1\Member\GivingController::TYPES, 'Expense']);
        }
    }
}
