<?php

namespace Tests\Feature\Finance;

use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\PaymentVoucher;
use App\Models\Transaction;
use App\Models\User;
use App\Services\LedgerService;
use App\Services\TransactionLedger;
use App\Services\WeeklyReport\WeeklyAnalysis;
use App\Services\WeeklyReport\WeeklyCover;
use App\Services\WeeklyReport\WeeklyReport;
use Database\Seeders\RolesAndPermissionsSeeder;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The "Bank Transfer" voucher category: money moved between the church's cash and bank accounts. */
class BankTransferVoucherTest extends TestCase
{
    use RefreshDatabase;

    private const WEEK = ['from' => '2026-10-05', 'to' => '2026-10-11'];

    private User $admin;

    /** @var array<string, Account> by code */
    private array $a = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = User::factory()->create()->assignRole('Super Admin');

        $this->account('1000', 'CURRENT ASSETS', 'Asset', group: true);
        $this->account('1400', 'FIXED ASSETS', 'Asset', group: true);
        foreach (['1100' => 'Cash on Hand', '1523' => 'AKRB (51)', '1524' => 'AKRB (52)', '1533' => 'CU Church'] as $code => $name) {
            $this->account($code, $name, 'Asset', '1000');
        }
        $this->account('1599', 'Closed Account', 'Asset', '1000', active: false);
        $this->account('1410', 'Furniture', 'Asset', '1400');
        $this->account('3200', 'Opening Balance Equity', 'Equity');
        $this->account('4101', 'English Service', 'Income');
        $this->account('5307', 'Repairs', 'Expense');

        // Cash on Hand holds 1,000.00 in the books.
        (new LedgerService())->postEntry([
            ['account_id' => $this->a['1100']->id, 'debit' => 1000, 'credit' => 0],
            ['account_id' => $this->a['3200']->id, 'debit' => 0, 'credit' => 1000],
        ], '2026-09-01', 'Opening', 'manual');

        $this->actingAs($this->admin);
    }

    private function account(string $code, string $name, string $type, ?string $parent = null, bool $group = false, bool $active = true): void
    {
        $this->a[$code] = Account::create(['code' => $code, 'name' => $name, 'type' => $type, 'is_group' => $group, 'is_active' => $active,
            'parent_id' => $parent ? $this->a[$parent]->id : null, 'sort_order' => (int) $code]);
    }

    private function id(string $code): int
    {
        return $this->a[$code]->id;
    }

    /** A transfer form: by default 400.00 from Cash on Hand to AKRB (51). */
    private function form(array $more = []): array
    {
        return $more + [
            'voucher_date' => '2026-10-07', 'payee' => 'The treasurer', 'description' => 'Banking the cash', 'category' => 'Transfer',
            'cash_account_id' => $this->id('1100'), 'account_id' => $this->id('1523'), 'amount' => '400.00', 'payment_method' => 'Cash',
        ];
    }

    private function raise(array $more = []): PaymentVoucher
    {
        $this->post(route('vouchers.store'), $this->form($more))->assertSessionHasNoErrors();

        return PaymentVoucher::latest('id')->first();
    }

    private function approved(array $more = []): PaymentVoucher
    {
        $voucher = $this->raise($more);
        $this->patch(route('vouchers.approve', $voucher));

        return $voucher->fresh();
    }

    private function done(array $more = []): PaymentVoucher
    {
        $voucher = $this->approved($more);
        $this->patch(route('vouchers.pay', $voucher))->assertSessionHas('success');

        return $voucher->fresh();
    }

    private function update(PaymentVoucher $voucher, array $more = [])
    {
        return $this->from(route('vouchers.edit', $voucher))->patch(route('vouchers.update', $voucher), $this->form($more));
    }

    private function transfers()
    {
        return JournalEntry::with('lines')->where('source_type', 'bank_transfer')->orderBy('id')->get();
    }

    /** @return list<array{int, float, float}> account, debit, credit; the debit line first */
    private function lines(JournalEntry $entry): array
    {
        return $entry->lines()->get()->sortByDesc('debit')
            ->map(fn ($l) => [(int) $l->account_id, (float) $l->debit, (float) $l->credit])->values()->all();
    }

    private function dom(string $url): DOMXPath
    {
        $document = new DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>' . $this->get($url)->assertOk()->getContent());
        libxml_clear_errors();

        return new DOMXPath($document);
    }

    /** The account ids of a select's options that carry an attribute (or all of them). */
    private function choices(DOMXPath $page, string $select, ?string $attribute = null): array
    {
        $filter = $attribute ? "[@{$attribute}]" : '';

        return array_map(fn ($o) => (int) $o->getAttribute('value'),
            iterator_to_array($page->query("//select[@name='{$select}']//option[@value!='']{$filter}")));
    }

    // ── creating ──────────────────────────────────────────────

    public function test_a_transfer_voucher_is_raised_pending_and_posts_nothing(): void
    {
        $before = JournalEntry::count();
        $voucher = $this->raise();

        $this->assertSame(['Transfer', 'Pending', $this->id('1100'), $this->id('1523')],
            [$voucher->category, $voucher->status, (int) $voucher->cash_account_id, (int) $voucher->account_id]);
        $this->assertSame($before, JournalEntry::count());
        $this->assertSame(0, Transaction::count());
    }

    public static function refused(): array
    {
        // from code, to code, other fields, field with the error
        return [
            'same account'          => ['1100', '1100', [], 'account_id'],
            'from an expense'       => ['5307', '1523', [], 'cash_account_id'],
            'from a fixed asset'    => ['1410', '1523', [], 'cash_account_id'],
            'to an expense'         => ['1100', '5307', [], 'account_id'],
            'to a fixed asset'      => ['1100', '1410', [], 'account_id'],
            'to a group'            => ['1100', '1000', [], 'account_id'],
            'from a closed account' => ['1599', '1523', [], 'cash_account_id'],
            'to a closed account'   => ['1100', '1599', [], 'account_id'],
            'no from'               => [null, '1523', [], 'cash_account_id'],
            'no to'                 => ['1100', null, [], 'account_id'],
            'no amount'             => ['1100', '1523', ['amount' => '0'], 'amount'],
            'negative amount'       => ['1100', '1523', ['amount' => '-5'], 'amount'],
            'no person'             => ['1100', '1523', ['payee' => ''], 'payee'],
        ];
    }

    #[DataProvider('refused')]
    public function test_a_bad_transfer_is_refused(?string $from, ?string $to, array $more, string $field): void
    {
        $this->post(route('vouchers.store'), $this->form($more + [
            'cash_account_id' => $from ? $this->id($from) : '', 'account_id' => $to ? $this->id($to) : '',
        ]))->assertSessionHasErrors($field);

        $this->assertSame(0, PaymentVoucher::count());
    }

    public function test_the_same_account_written_differently_is_still_the_same_account(): void
    {
        $this->post(route('vouchers.store'), $this->form(['cash_account_id' => (string) $this->id('1100'), 'account_id' => '0' . $this->id('1100')]))
            ->assertSessionHasErrors('account_id');

        $this->assertSame(0, PaymentVoucher::count());
    }

    public function test_a_refused_form_comes_back_as_it_was_filled_in_with_the_reason(): void
    {
        $this->followingRedirects()->from(route('vouchers.create'))
            ->post(route('vouchers.store'), $this->form(['account_id' => $this->id('1100')]))
            ->assertSee('The From and To accounts must be different.')
            ->assertSee('<option value="Transfer" selected>', false);
    }

    public function test_the_create_form_offers_bank_transfer_and_marks_the_accounts_it_may_use(): void
    {
        $page = $this->dom(route('vouchers.create'));
        $active = [$this->id('1100'), $this->id('1523'), $this->id('1524'), $this->id('1533')];

        $this->assertSame('Bank Transfer', trim($page->query("//select[@name='category']/option[@value='Transfer']")->item(0)->textContent));
        $this->assertSame($active, $this->choices($page, 'account_id', 'data-transfer'));
        $this->assertSame($active, $this->choices($page, 'cash_account_id', 'data-transfer'));
        // An Asset is never charged to a cash or bank account, open or closed.
        $this->assertSame([...$active, $this->id('1599')], $this->choices($page, 'account_id', 'data-cash'));
    }

    // ── paying ────────────────────────────────────────────────

    public function test_mark_done_posts_one_entry_to_from_and_no_transaction(): void
    {
        $voucher = $this->approved();
        $this->get(route('vouchers.show', $voucher))->assertSee('Mark Done &amp; Post', false)->assertDontSee('Mark Paid');

        $this->patch(route('vouchers.pay', $voucher))->assertSessionHas('success');

        $entry = $this->transfers()->sole();
        $this->assertSame([$voucher->id, '2026-10-07', "Voucher {$voucher->voucher_no}: Banking the cash"],
            [(int) $entry->source_id, $entry->entry_date->toDateString(), $entry->description]);
        $this->assertSame([[$this->id('1523'), 400.0, 0.0], [$this->id('1100'), 0.0, 400.0]], $this->lines($entry));
        $this->assertSame(0, Transaction::withTrashed()->count());
        $voucher->refresh();
        $this->assertSame(['Paid', null, $this->admin->id], [$voucher->status, $voucher->transaction_id, (int) $voucher->paid_by]);
        $this->get(route('vouchers.show', $voucher))->assertSee($entry->reference)->assertDontSee('as transaction');
    }

    public function test_mark_done_twice_posts_once_under_a_row_lock(): void
    {
        $voucher = $this->approved();
        $locks = [];
        DB::listen(function ($query) use (&$locks) {
            if (str_contains($query->sql, '`payment_vouchers`') && str_contains($query->sql, 'for update')) {
                $locks[] = $query->sql;
            }
        });

        $this->patch(route('vouchers.pay', $voucher))->assertSessionHas('success');
        $this->patch(route('vouchers.pay', $voucher))->assertSessionHas('error', 'Only approved vouchers can be paid.');

        $this->assertCount(1, $this->transfers());
        $this->assertCount(2, $locks);
    }

    public function test_a_voucher_that_is_not_approved_posts_nothing(): void
    {
        $voucher = $this->raise();

        $this->patch(route('vouchers.pay', $voucher))->assertSessionHas('error');

        $this->assertCount(0, $this->transfers());
    }

    public function test_overdrawing_warns_first_and_posts_only_once_confirmed(): void
    {
        $voucher = $this->approved(['amount' => '1000.01']);

        $this->from(route('vouchers.show', $voucher))->patch(route('vouchers.pay', $voucher))
            ->assertSessionHas('overdraw', ['balance' => 1000, 'after' => -0.01]);
        $this->assertCount(0, $this->transfers());
        $this->assertSame('Approved', $voucher->fresh()->status);

        $this->followingRedirects()->from(route('vouchers.show', $voucher))->patch(route('vouchers.pay', $voucher))
            ->assertSee('Nothing has been posted yet')->assertSee('name="confirm_overdraw"', false)
            ->assertSee('holds GHS 1,000.00')->assertSee('would leave GHS -0.01');
        $this->assertCount(0, $this->transfers());

        $this->patch(route('vouchers.pay', $voucher), ['confirm_overdraw' => '1'])->assertSessionHas('success');
        $this->assertCount(1, $this->transfers());
        $this->assertSame('Paid', $voucher->fresh()->status);
    }

    public function test_emptying_an_account_exactly_is_not_an_overdraw(): void
    {
        $this->done(['amount' => '1000.00']);

        $this->assertCount(1, $this->transfers());
    }

    public function test_a_transfer_whose_account_is_gone_is_not_posted(): void
    {
        $voucher = $this->approved();
        $voucher->update(['account_id' => null]);

        $this->patch(route('vouchers.pay', $voucher))->assertSessionHas('error');

        $this->assertCount(0, $this->transfers());
        $this->assertSame('Approved', $voucher->fresh()->status);
    }

    // ── editing and deleting ──────────────────────────────────

    public function test_editing_a_paid_transfer_re_posts_its_one_entry(): void
    {
        $voucher = $this->done();

        $this->update($voucher, ['amount' => '250.50', 'account_id' => $this->id('1524'), 'voucher_date' => '2026-10-09'])->assertSessionHas('success');

        $entry = $this->transfers()->sole();
        $this->assertSame([$voucher->id, '2026-10-09'], [(int) $entry->source_id, $entry->entry_date->toDateString()]);
        $this->assertSame([[$this->id('1524'), 250.5, 0.0], [$this->id('1100'), 0.0, 250.5]], $this->lines($entry));
        $this->assertSame(0, Transaction::withTrashed()->count());
        $this->assertSame('Paid', $voucher->fresh()->status);
    }

    public function test_adding_only_the_paper_number_leaves_the_entry_alone(): void
    {
        $voucher = $this->done();
        $entry = $this->transfers()->sole();

        $this->update($voucher, ['paper_voucher_no' => '000 2001'])->assertSessionHas('success');

        $this->assertSame($entry->id, $this->transfers()->sole()->id);
    }

    public function test_an_account_closed_since_can_stay_on_its_own_voucher(): void
    {
        $voucher = $this->done();
        $this->a['1523']->update(['is_active' => false]);

        $this->update($voucher, ['paper_voucher_no' => '7'])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertContains($this->id('1523'), $this->choices($this->dom(route('vouchers.edit', $voucher)), 'account_id', 'data-transfer'));
        $this->post(route('vouchers.store'), $this->form())->assertSessionHasErrors('account_id');
    }

    public function test_editing_to_the_same_account_is_refused(): void
    {
        $voucher = $this->done();

        $this->update($voucher, ['account_id' => $this->id('1100')])->assertSessionHasErrors('account_id');

        $this->assertSame($this->id('1523'), (int) $voucher->fresh()->account_id);
    }

    public function test_deleting_a_paid_transfer_removes_its_entry_and_no_other(): void
    {
        $keep = $this->done(['amount' => '1.00']);
        $voucher = $this->done();

        $this->delete(route('vouchers.destroy', $voucher))->assertSessionHas('success');

        $this->assertNull($voucher->fresh());
        $this->assertSame([$keep->id], $this->transfers()->pluck('source_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame(2, DB::table('journal_lines')->whereIn('journal_entry_id', $this->transfers()->pluck('id'))->count());
        $this->assertSame(4, DB::table('journal_lines')->count());   // that one and the opening entry
    }

    public function test_a_paid_voucher_cannot_change_between_transfer_and_expense_or_asset(): void
    {
        $transfer = $this->done();
        $expense = $this->approved(['category' => 'Expense', 'account_id' => $this->id('5307')]);
        $this->patch(route('vouchers.pay', $expense));
        $entries = JournalEntry::count();

        $this->update($transfer, ['category' => 'Expense', 'account_id' => $this->id('5307')])->assertSessionHas('error');
        $this->update($transfer, ['category' => 'Asset', 'account_id' => $this->id('1410')])->assertSessionHas('error');
        $this->update($expense)->assertSessionHas('error');

        $this->assertSame(['Transfer', 'Expense'], [$transfer->fresh()->category, $expense->fresh()->category]);
        $this->assertSame($entries, JournalEntry::count());
        $this->assertSame(1, Transaction::count());
        $this->assertSame(['Transfer'], $this->categories(route('vouchers.edit', $transfer)));
        $this->assertSame(['Expense', 'Asset'], $this->categories(route('vouchers.edit', $expense)));
    }

    private function categories(string $url): array
    {
        return array_map(fn ($o) => $o->getAttribute('value'), iterator_to_array($this->dom($url)->query("//select[@name='category']/option")));
    }

    public function test_an_unpaid_voucher_may_change_category(): void
    {
        $voucher = $this->approved();

        $this->update($voucher, ['category' => 'Expense', 'account_id' => $this->id('5307')])->assertSessionHas('success');
        $this->assertSame('Expense', $voucher->fresh()->category);

        $this->update($voucher)->assertSessionHas('success');
        $this->assertSame('Transfer', $voucher->fresh()->category);
        $this->assertCount(0, $this->transfers());
    }

    // ── the Bank page ─────────────────────────────────────────

    public function test_the_bank_page_sends_a_voucher_entry_to_its_voucher(): void
    {
        $voucher = $this->done();
        $entry = $this->transfers()->sole();
        $lines = $this->lines($entry);

        $this->get(route('bank.index'))->assertSee("Voucher {$voucher->voucher_no}")->assertSee(route('vouchers.show', $voucher), false)
            ->assertDontSee(route('bank.edit', $entry), false)->assertDontSee('name="_method" value="DELETE"', false);

        $this->get(route('bank.edit', $entry))->assertRedirect(route('vouchers.show', $voucher))->assertSessionHas('error');
        $this->put(route('bank.update', $entry), ['kind' => 'deposit', 'from_account_id' => $this->id('1100'), 'to_account_id' => $this->id('1524'),
            'amount' => 1, 'entry_date' => '2026-10-08'])->assertRedirect(route('vouchers.show', $voucher))->assertSessionHas('error');
        $this->delete(route('bank.destroy', $entry))->assertRedirect(route('vouchers.show', $voucher))->assertSessionHas('error');

        $this->assertSame($lines, $this->lines($this->transfers()->sole()));
    }

    public function test_an_entry_made_on_the_bank_page_is_edited_and_deleted_there_as_before(): void
    {
        $this->done();   // a voucher entry beside it
        $form = ['kind' => 'deposit', 'from_account_id' => $this->id('1100'), 'to_account_id' => $this->id('1524'), 'amount' => 20, 'entry_date' => '2026-10-08'];
        $this->post(route('bank.store'), $form)->assertSessionHas('success');
        $entry = $this->transfers()->last();
        $this->assertNull($entry->source_id);

        $this->get(route('bank.index'))->assertSee(route('bank.edit', $entry), false);
        $this->get(route('bank.edit', $entry))->assertOk();
        $this->put(route('bank.update', $entry), ['amount' => 30] + $form)->assertRedirect(route('bank.index'))->assertSessionHas('success');
        $this->assertSame(30.0, $this->lines($entry)[0][1]);
        $this->delete(route('bank.destroy', $entry))->assertSessionHas('success');
        $this->assertCount(1, $this->transfers());
    }

    public function test_the_weekly_report_links_a_voucher_entry_to_the_voucher(): void
    {
        // 1533 is not one of the church's accounts, so the report lists the entry among its checks.
        $voucher = $this->done(['account_id' => $this->id('1533')]);
        $entry = $this->transfers()->sole();

        $this->get(route('finance.weekly-report', self::WEEK))->assertOk()
            ->assertSee(route('vouchers.show', $voucher), false)->assertDontSee(route('bank.edit', $entry), false);

        $this->post(route('bank.store'), ['kind' => 'deposit', 'from_account_id' => $this->id('1100'), 'to_account_id' => $this->id('1533'),
            'amount' => 5, 'entry_date' => '2026-10-08']);
        $this->get(route('finance.weekly-report', self::WEEK))->assertSee(route('bank.edit', $this->transfers()->last()), false);
    }

    // ── what a transfer must not change ───────────────────────

    public function test_payments_receipts_and_reports_do_not_count_a_transfer(): void
    {
        $income = Transaction::create(['type' => 'Offering', 'category' => 'Income', 'account_id' => $this->id('4101'), 'amount' => 900,
            'transaction_date' => '2026-10-07', 'payment_method' => 'Cash', 'status' => 'Confirmed']);
        app(TransactionLedger::class)->repost($income, $this->id('1100'));
        $expense = $this->approved(['category' => 'Expense', 'account_id' => $this->id('5307'), 'amount' => '75.50']);
        $this->patch(route('vouchers.pay', $expense));

        $before = $this->figures();
        $this->assertSame([900.0, 75.5, 75.5], [$before['cash']['totalReceipts'], $before['cash']['totalPayments'], $before['paid']]);

        $this->done();

        $this->assertSame($before, $this->figures());

        $trial = $this->get(route('finance.trial-balance'))->assertOk();
        $this->assertTrue($trial->viewData('balanced'));
        $sheet = $this->get(route('finance.balance-sheet'))->assertOk();
        $this->assertTrue($sheet->viewData('balanced'));
        $this->assertSame(400.0, (float) $sheet->viewData('assets')->first(fn ($r) => $r->account->code === '1523')->balance);

        $report = app(WeeklyReport::class)->build(self::WEEK['from'], self::WEEK['to']);
        $listed = app(WeeklyAnalysis::class)->build($report)['transfers'];
        $this->assertSame([['Cash on Hand', 'AKRB (51)', 400.0]], array_map(fn ($t) => [$t['from'], $t['to'], $t['amount']], $listed));
        $this->get(route('finance.weekly-report', self::WEEK))
            ->assertSeeInOrder(['TRANSFERS BETWEEN OWN ACCOUNTS', 'GHS 400.00 from Cash on Hand to AKRB (51)']);
    }

    /** Receipts and payments as each place counts them. */
    private function figures(): array
    {
        $only = fn (array $data, array $keys) => array_map(fn ($v) => (float) $v, array_intersect_key($data, array_flip($keys)));
        $page = fn (string $route, array $query) => $this->get(route($route, $query))->assertOk()->original->getData();
        $range = ['from' => '2026-01-01', 'to' => '2026-12-31'];
        $report = app(WeeklyReport::class)->build(self::WEEK['from'], self::WEEK['to']);

        return [
            'cash'      => $only($page('finance.cash-summary', $range), ['totalReceipts', 'totalPayments', 'netCash']),
            'statement' => $only($page('finance.statement', $range), ['totalIncome', 'totalExpense', 'netBalance']),
            'weekly'    => $only($report, ['total_receipts', 'total_payments', 'balance']),
            'cover'     => app(WeeklyCover::class)->build($report),
            'paid'      => (float) $page('vouchers.index', [])['stats']['paid'],
        ];
    }

    // ── Asset vouchers ────────────────────────────────────────

    public function test_an_asset_cannot_be_charged_to_a_cash_or_bank_account(): void
    {
        foreach (['1523', '1599'] as $code) {
            $this->post(route('vouchers.store'), $this->form(['category' => 'Asset', 'account_id' => $this->id($code)]))
                ->assertSessionHasErrors('account_id');
        }
        $this->assertSame(0, PaymentVoucher::count());

        $this->post(route('vouchers.store'), $this->form(['category' => 'Asset', 'account_id' => $this->id('1410')]))->assertSessionHasNoErrors();
        $voucher = PaymentVoucher::sole();
        $this->update($voucher, ['category' => 'Asset', 'account_id' => $this->id('1524')])->assertSessionHasErrors('account_id');
        $this->assertContains($this->id('1524'), $this->choices($this->dom(route('vouchers.edit', $voucher)), 'account_id', 'data-cash'));
    }

    public function test_an_older_asset_voucher_on_a_cash_account_can_still_be_edited(): void
    {
        $voucher = $this->raise(['category' => 'Expense', 'account_id' => $this->id('5307')]);
        $voucher->update(['category' => 'Asset', 'account_id' => $this->id('1523')]);   // as raised before

        $page = $this->dom(route('vouchers.edit', $voucher));
        $this->assertNotContains($this->id('1523'), $this->choices($page, 'account_id', 'data-cash'));
        $this->update($voucher, ['category' => 'Asset', 'paper_voucher_no' => '9'])->assertSessionHasNoErrors();
        $this->update($voucher, ['category' => 'Asset', 'account_id' => $this->id('1524')])->assertSessionHasErrors('account_id');
    }

    // ── list and print ────────────────────────────────────────

    public function test_the_list_shows_the_badge_and_the_accounts_and_search_still_works(): void
    {
        $this->done();
        $this->raise(['category' => 'Expense', 'account_id' => $this->id('5307'), 'description' => 'Light bill']);

        $page = $this->dom(route('vouchers.index'));
        $badges = $page->query('//div[@data-transfer]');
        $this->assertSame(1, $badges->length);
        $this->assertSame('Transfer Cash on Hand → AKRB (51)', preg_replace('~\s+~', ' ', trim($badges->item(0)->textContent)));

        $this->assertSame(['Banking the cash'], $this->get(route('vouchers.index', ['search' => 'banking']))->viewData('vouchers')->pluck('description')->all());
        $this->assertCount(2, $this->get(route('vouchers.index', ['search' => '400']))->viewData('vouchers'));
    }

    public function test_the_printout_is_a_transfer_voucher(): void
    {
        $voucher = $this->raise();

        $this->get(route('vouchers.print', $voucher))->assertOk()
            ->assertSee('TRANSFER VOUCHER')->assertSee('Transfer Voucher')
            ->assertSeeInOrder(['>From</td><td>Cash on Hand', '>To</td><td>AKRB (51)', '>Handled by</td><td>The treasurer'], false)
            ->assertDontSee('PAYMENT VOUCHER')->assertDontSee('Category')->assertDontSee('Payee');

        $payment = $this->raise(['category' => 'Expense', 'account_id' => $this->id('5307')]);
        $this->get(route('vouchers.print', $payment))->assertSee('PAYMENT VOUCHER')->assertSee('Category')
            ->assertSee('Pay To (Payee)')->assertDontSee('Handled');
    }
}
