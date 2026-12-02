<?php

namespace Tests\Feature\Finance;

use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\PaymentVoucher;
use App\Models\Transaction;
use App\Models\User;
use App\Services\WeeklyReport\WeeklyAnalysis;
use App\Services\WeeklyReport\WeeklyReport;
use Database\Seeders\ChartOfAccountsSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Six expense accounts: the migration, the voucher and entry forms, the ledger and the weekly report. */
class NewExpenseAccountsTest extends TestCase
{
    use RefreshDatabase;

    /** name => [code on the church's chart, parent code] */
    private const ACCOUNTS = [
        "Christ Ambassadors (CA's)"             => ['5107', '5100'],
        'Youth Ministry'                        => ['5108', '5100'],
        'Joy Fellowship'                        => ['5109', '5100'],
        'Atonsu District / Ash East / AG Ghana' => ['5206', '5200'],
        'Meetings'                              => ['5207', '5200'],
        'Official Entertainment'                => ['5208', '5200'],
    ];

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-02 12:00:00'));
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(ChartOfAccountsSeeder::class);
        $this->admin = User::factory()->create()->assignRole('Super Admin');

        // As in the live chart: two later accounts took 5314 and 5315 under 5100.
        $this->account('5314', 'Children Ministry', 'Expense', '5100');
        $this->account('5315', 'Men Ministry', 'Expense', '5100');
        $this->account('1000', 'CURRENT ASSETS', 'Asset', null, true);
        $this->account('1100', 'Cash on Hand', 'Asset', '1000');
    }

    private function account(string $code, string $name, string $type, ?string $parent = null, bool $group = false): Account
    {
        return Account::create(['code' => $code, 'name' => $name, 'type' => $type, 'is_group' => $group, 'is_active' => true,
            'parent_id' => $parent ? Account::where('code', $parent)->sole()->id : null, 'sort_order' => (int) $code]);
    }

    /** The chart before the migration. */
    private function without(): void
    {
        Account::whereIn('code', array_column(self::ACCOUNTS, 0))->delete();
    }

    private function migrateAccounts(): void
    {
        (require database_path('migrations/2026_12_02_100200_add_department_and_administration_expense_accounts.php'))->up();
    }

    private function rows(): array
    {
        return DB::table('accounts')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    public function test_the_migration_adds_each_account_once_with_the_right_code_parent_type_and_name(): void
    {
        $this->without();
        $before = $this->rows();
        $lastSibling = Account::whereNotNull('parent_id')->get()->groupBy('parent_id')->map->max('sort_order');

        $this->migrateAccounts();
        $once = $this->rows();
        $this->migrateAccounts();

        $this->assertSame($once, $this->rows());
        $this->assertSame($before, array_slice($once, 0, count($before)));   // nothing else changed
        $this->assertCount(count($before) + 6, $once);
        foreach (self::ACCOUNTS as $name => [$code, $parent]) {
            $account = Account::where('code', $code)->sole();
            $this->assertSame([$name, 'Expense', $parent, false, true],
                [$account->name, $account->type, $account->parent->code, $account->is_group, $account->is_active], $code);
            $this->assertGreaterThan($lastSibling[$account->parent_id], $account->sort_order);
        }
    }

    public function test_a_name_already_under_its_parent_is_skipped_and_a_used_code_is_stepped_over(): void
    {
        $this->without();
        $this->account('5150', 'Meetings', 'Expense', '5200');       // already there, under another code
        $this->account('5107', 'Something Else', 'Expense', '5300'); // the first department code is taken

        $this->migrateAccounts();

        $this->assertSame(1, Account::where('name', 'Meetings')->count());
        $this->assertSame('5108', Account::where('name', "Christ Ambassadors (CA's)")->sole()->code);
        $this->assertSame('5207', Account::where('name', 'Official Entertainment')->sole()->code);
    }

    public function test_a_missing_parent_group_is_left_alone(): void
    {
        $this->without();
        Account::where('code', '5200')->delete();
        $before = Account::count();

        $this->migrateAccounts();

        $this->assertSame($before + 3, Account::count());
        $this->assertSame(0, Account::where('name', 'Meetings')->count());

        Account::query()->delete();
        $this->migrateAccounts();
        $this->assertSame(0, Account::count());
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

    private function offered(string $url): array
    {
        return array_map(fn ($o) => preg_replace('~ \(Expense\)$~', '', trim($o->textContent)),
            iterator_to_array($this->dom($url)->query("//select[@name='account_id']//option")));
    }

    public function test_the_voucher_and_the_expense_entry_forms_offer_all_six(): void
    {
        $this->without();
        $this->migrateAccounts();

        $voucher = $this->offered(route('vouchers.create'));
        $this->withSession(['_old_input' => ['type' => 'Expense', 'category' => 'Expense']]);
        $entry = $this->offered(route('finance.create'));

        foreach (self::ACCOUNTS as $name => [$code]) {
            $this->assertContains("{$code} — {$name}", $voucher);
            $this->assertContains("{$code} — {$name}", $entry);
        }
    }

    public static function accounts(): array
    {
        // name, Weekly Returns line key and label, Analysis section
        return [
            'CA'            => ["Christ Ambassadors (CA's)", 'christ_ambassadors_expense', "Christ Ambassadors (CA's)", 'auxiliary'],
            'youth'         => ['Youth Ministry', 'youth_ministry_expense', 'Youth Ministry', 'auxiliary'],
            'joy'           => ['Joy Fellowship', 'joy_fellowship_expense', 'Joy Fellowship', 'auxiliary'],
            'district'      => ['Atonsu District / Ash East / AG Ghana', 'general', 'General Expenses', 'akrb_51'],
            'meetings'      => ['Meetings', 'general', 'General Expenses', 'akrb_51'],
            'entertainment' => ['Official Entertainment', 'general', 'General Expenses', 'akrb_51'],
        ];
    }

    #[DataProvider('accounts')]
    public function test_a_voucher_charged_to_it_posts_as_an_expense_and_lands_on_its_report_lines(string $name, string $key, string $label, string $section): void
    {
        $account = Account::where('name', $name)->where('type', 'Expense')->sole();
        $cash = Account::where('code', '1100')->sole();

        $this->actingAs($this->admin)->post(route('vouchers.store'), [
            'voucher_date' => '2026-12-02', 'payee' => 'A supplier', 'description' => 'Test payment', 'category' => 'Expense',
            'account_id' => $account->id, 'cash_account_id' => $cash->id, 'amount' => '45.50', 'payment_method' => 'Cash',
        ])->assertSessionHasNoErrors();
        $voucher = PaymentVoucher::sole();
        $this->patch(route('vouchers.approve', $voucher))->assertSessionHasNoErrors();
        $this->patch(route('vouchers.pay', $voucher))->assertSessionHasNoErrors();

        $transaction = Transaction::sole();
        $this->assertSame(['Expense', 'Expense', $account->id], [$transaction->type, $transaction->category, (int) $transaction->account_id]);
        $lines = JournalEntry::where('source_type', 'transaction')->where('source_id', $transaction->id)->sole()->lines;
        $this->assertSame([[$account->id, 45.5, 0.0], [$cash->id, 0.0, 45.5]],
            $lines->sortByDesc('debit')->map(fn ($l) => [(int) $l->account_id, (float) $l->debit, (float) $l->credit])->values()->all());

        $report = app(WeeklyReport::class)->build('2026-11-30', '2026-12-06');
        $analysis = app(WeeklyAnalysis::class)->build($report);

        $this->assertSame([[$key, $label, 45.5]], array_map(fn ($l) => [$l['key'], $l['label'], $l['amount']], $report['payments']));
        $this->assertNull($analysis['other']);
        $this->assertSame([], $analysis['differences']);
        $spent = array_filter(array_column($analysis['sections'], 'expenditure', 'key'));
        $this->assertSame([$section => 45.5], $spent);
    }

    public function test_the_income_accounts_of_the_same_names_stay_on_their_receipt_lines(): void
    {
        foreach (['4414' => 'youth_ministry', '4710' => 'joy_fellowship'] as $code => $key) {
            $transaction = Transaction::create(['type' => 'Departments', 'category' => 'Income', 'account_id' => Account::where('code', $code)->sole()->id,
                'amount' => 10, 'transaction_date' => '2026-12-02', 'payment_method' => 'Cash', 'status' => 'Confirmed']);
            app(\App\Services\TransactionLedger::class)->repost($transaction, Account::where('code', '1100')->sole()->id);
        }

        $report = app(WeeklyReport::class)->build('2026-11-30', '2026-12-06');

        $this->assertEqualsCanonicalizing(['youth_ministry', 'joy_fellowship'], array_column($report['receipts'], 'key'));
        $this->assertSame([], $report['payments']);
    }
}
