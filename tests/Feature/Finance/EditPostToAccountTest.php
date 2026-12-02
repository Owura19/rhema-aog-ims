<?php

namespace Tests\Feature\Finance;

use App\Models\Account;
use App\Models\Harvest;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Loan;
use App\Models\LoanRepayment;
use App\Models\Member;
use App\Models\Pledge;
use App\Models\PledgePayment;
use App\Models\PledgePurpose;
use App\Models\SmsLog;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Loans\LoanService;
use App\Services\TransactionLedger;
use App\Services\WeeklyReport\WeeklyAnalysis;
use App\Services\WeeklyReport\WeeklyBankBalances;
use App\Services\WeeklyReport\WeeklyReport;
use Database\Seeders\RolesAndPermissionsSeeder;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Correcting "Post to Account" on the Finance edit page. Today is 30 November 2026. */
class EditPostToAccountTest extends TestCase
{
    use RefreshDatabase;

    private const TODAY = '2026-11-30';
    private const HELP = 'Changing this moves the entry in the ledger. It does not change the type, the pledge or the loan.';

    private User $admin;
    private Member $member;

    /** @var array<string, Account> by code */
    private array $a = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse(self::TODAY . ' 12:00:00'));
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = User::factory()->create()->assignRole('Super Admin');

        $this->account('1000', 'CURRENT ASSETS', 'Asset', null, true);
        foreach (['1100' => 'Cash on Hand', '1523' => 'Bank 51', '1527' => 'Tithe on Tithe', '1536' => 'Harvest Account'] as $code => $name) {
            $this->account((string) $code, $name, 'Asset', '1000');
        }
        $this->account('1410', 'Computers', 'Asset');
        $this->account('1420', 'Furniture', 'Asset');
        $this->account('2000', 'LIABILITIES', 'Liability', null, true);
        $this->account('2100', 'Loans Payable', 'Liability', '2000');
        $this->account('3000', 'EQUITY', 'Equity', null, true);
        $this->account('4000', 'INCOME', 'Income', null, true);
        foreach (['4101' => 'First Service', '4102' => 'Second Service', '4103' => 'Joint Service', '4700' => 'Other Income'] as $code => $name) {
            $this->account((string) $code, $name, 'Income', '4000');
        }
        $this->account('4200', 'Tithe', 'Income', '4000');
        $this->account('4300', 'Harvest', 'Income', '4000');
        $this->account('4500', 'Project Offering', 'Income', '4000');
        $this->account('5000', 'EXPENSES', 'Expense', null, true);
        $this->account('5201', 'General Expense', 'Expense', '5000');
        $this->account('5307', 'Repairs', 'Expense', '5000');

        $this->member = Member::create(['first_name' => 'Ama', 'last_name' => 'Mensah', 'phone' => '0241234567']);
    }

    private function account(string $code, string $name, string $type, ?string $parent = null, bool $group = false): void
    {
        $this->a[$code] = Account::create(['code' => $code, 'name' => $name, 'type' => $type, 'is_group' => $group, 'is_active' => true,
            'parent_id' => $parent ? $this->a[$parent]->id : null, 'sort_order' => (int) $code]);
    }

    private function record(array $more = []): Transaction
    {
        $this->actingAs($this->admin)->post(route('finance.store'), $more + [
            'type' => 'Tithe', 'category' => 'Income', 'account_id' => $this->a['4200']->id, 'cash_account_id' => $this->a['1100']->id,
            'amount' => '100.00', 'member_id' => $this->member->id, 'transaction_date' => self::TODAY, 'payment_method' => 'Cash', 'status' => 'Confirmed',
        ])->assertSessionHasNoErrors()->assertRedirect();

        return Transaction::latest('id')->firstOrFail();
    }

    /** An Offering, which may be posted to any of the service accounts. */
    private function offering(array $more = []): Transaction
    {
        return $this->record($more + ['type' => 'Offering', 'account_id' => $this->a['4101']->id]);
    }

    /** Moves a record to another account behind the form's back, as older mistakes were made. */
    private function mispost(Transaction $transaction, string $code): Transaction
    {
        $cash = app(TransactionLedger::class)->cashAccountId($transaction);
        $transaction->update(['account_id' => $this->a[$code]->id]);
        app(TransactionLedger::class)->repost($transaction, $cash);

        return $transaction->fresh();
    }

    /** Harvest money posted to the Tithe account by mistake, paid on a member's harvest pledge. */
    private function mispostedHarvest(): Transaction
    {
        $harvest = Harvest::create(['name' => 'Harvest 2026', 'year' => 2026, 'target_amount' => 1000, 'status' => 'Active']);
        $pledge = Pledge::create([
            'member_id' => $this->member->id, 'pledge_purpose_id' => PledgePurpose::firstOrCreate(['name' => 'Harvest'])->id,
            'harvest_id' => $harvest->id, 'amount_pledged' => 500, 'date_pledged' => '2026-11-01', 'status' => 'Active',
        ]);

        return $this->mispost($this->record(['type' => 'Harvest', 'account_id' => $this->a['4300']->id, 'amount' => '200.00',
            'harvest_id' => $harvest->id, 'pledge_id' => $pledge->id]), '4200');
    }

    /** The edit form as the browser sends it back, with the given changes. */
    private function form(Transaction $transaction, array $changes = []): array
    {
        $t = $transaction->fresh();
        $payment = PledgePayment::with('pledge')->where('transaction_id', $t->id)->first();

        return $changes + [
            'member_id' => (string) $t->member_id, 'payer_name' => (string) $t->payer_name, 'church_service_id' => (string) $t->church_service_id,
            'type' => $t->type, 'subcategory' => (string) $t->subcategory, 'category' => $t->category,
            'account_id' => (string) $t->account_id, 'cash_account_id' => (string) $this->a['1100']->id,
            'amount' => (string) $t->amount, 'transaction_date' => $t->transaction_date->toDateString(),
            'payment_method' => $t->payment_method, 'status' => $t->status, 'mobile_money_number' => (string) $t->mobile_money_number,
            'cheque_number' => (string) $t->cheque_number, 'bank_name' => (string) $t->bank_name, 'description' => (string) $t->description,
            'harvest_id' => (string) $payment?->pledge->harvest_id, 'pledge_id' => (string) $payment?->pledge_id,
        ];
    }

    private function submit(Transaction $transaction, array $changes = [], ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->admin)->from(route('finance.edit', $transaction))
            ->put(route('finance.update', $transaction), $this->form($transaction, $changes));
    }

    private function move(Transaction $transaction, string $code, array $changes = []): TestResponse
    {
        return $this->submit($transaction, ['account_id' => (string) $this->a[$code]->id] + $changes)
            ->assertSessionHasNoErrors()->assertRedirect(route('finance.show', $transaction));
    }

    /** @return list<array{string, float, float}> [account code, debit, credit] of the transaction's ledger entry */
    private function posted(Transaction $transaction): array
    {
        $codes = Account::pluck('code', 'id');

        return JournalEntry::where('source_type', 'transaction')->where('source_id', $transaction->id)->sole()->lines
            ->sortByDesc('debit')->map(fn ($l) => [$codes[$l->account_id], (float) $l->debit, (float) $l->credit])->values()->all();
    }

    /** Everything a correction might disturb. */
    private function everything(): array
    {
        $rows = fn (string $model) => $model::query()->orderBy('id')->get()->map->getAttributes()->all();

        return array_map($rows, [Transaction::class, JournalEntry::class, JournalLine::class, PledgePayment::class, Pledge::class,
            Loan::class, LoanRepayment::class, SmsLog::class]);
    }

    private function week(): array
    {
        $report = app(WeeklyReport::class)->build('2026-11-30', '2026-12-06');
        $analysis = app(WeeklyAnalysis::class)->build($report);
        $receipts = array_column($report['receipts'], null, 'key');
        $note = fn (string $key) => [
            'amount' => $receipts[$key]['amount'] ?? 0.0,
            'rows'   => array_column($receipts[$key]['rows'] ?? [], 'amount'),
        ];

        return [
            'tithe_note'     => $note('tithes'),
            'harvest_note'   => $note('harvest_project'),
            'tithe'          => $report['tithe'],
            'totals'         => [$report['total_receipts'], $report['total_payments'], $report['balance']],
            'sections'       => array_column($analysis['sections'], 'gross', 'key'),
            'bank'           => array_column(app(WeeklyBankBalances::class)->build($report, $analysis)['rows'], 'deposit', 'code'),
            'differences'    => $analysis['differences'],
        ];
    }

    public function test_moving_harvest_money_from_tithe_to_harvest_moves_the_report_and_nothing_else(): void
    {
        $service = app(LoanService::class);
        $loan = $service->create([
            'lender' => 'Test Credit Union', 'liability_account_id' => $this->a['2100']->id, 'opening_balance' => 1000,
            'opening_date' => '2026-11-20', 'opening_counter_account_id' => $service->openingEquityAccount()->id,
            'repayment_start_date' => '2026-11-21', 'counted_types' => Loan::DEFAULT_TYPES, 'repayment_source' => Loan::SOURCE_RECEIVED,
        ], $this->admin->id);
        $this->record(['amount' => '500.00']);   // a real tithe
        $harvest = $this->mispostedHarvest();

        $repayment = LoanRepayment::sole();
        $repaymentEntry = JournalEntry::with('lines')->where('source_type', 'loan_repayment')->sole()->toArray();
        $payment = PledgePayment::sole()->getAttributes();
        $texts = SmsLog::count();
        $this->assertGreaterThan(0, $texts);   // receipts do go out here, so a new one would show
        $balance = $loan->fresh()->getAttributes();
        $before = $this->week();
        $kept = $harvest->fresh()->only(['type', 'category', 'amount', 'transaction_date', 'member_id', 'status', 'reference']);

        $this->move($harvest, '4300');

        $this->assertSame((int) $this->a['4300']->id, (int) $harvest->fresh()->account_id);
        $this->assertEquals($kept, $harvest->fresh()->only(array_keys($kept)));
        $this->assertSame([['1100', 200.0, 0.0], ['4300', 0.0, 200.0]], $this->posted($harvest));

        $after = $this->week();
        $this->assertSame([700.0, 500.0], [$before['tithe_note']['amount'], $after['tithe_note']['amount']]);
        $this->assertSame([500.0], $after['tithe_note']['rows']);
        $this->assertSame([0.0, 200.0], [(float) $before['harvest_note']['amount'], $after['harvest_note']['amount']]);
        $this->assertSame([200.0], $after['harvest_note']['rows']);
        $this->assertSame(['total' => 700.0, 'eighty' => 560.0, 'twenty' => 140.0], $before['tithe']);
        $this->assertSame(['total' => 500.0, 'eighty' => 400.0, 'twenty' => 100.0], $after['tithe']);
        $this->assertSame($before['totals'], $after['totals']);
        $this->assertSame(700.0, $after['totals'][0]);
        $this->assertGreaterThan(0, $after['totals'][1]);   // the loan repayment

        foreach (['sections', 'bank'] as $page) {
            [$tithe, $tenth, $proceeds] = $page === 'sections' ? ['akrb_51', 'tithe_on_tithe', 'harvest'] : ['1523', '1527', '1536'];
            $change = fn (string $key) => round($after[$page][$key] - $before[$page][$key], 2);
            $this->assertSame([-160.0, -40.0, 200.0], [$change($tithe), $change($tenth), $change($proceeds)], $page);
        }
        $this->assertSame([], $after['differences']);

        $this->assertSame($repayment->getAttributes(), LoanRepayment::sole()->getAttributes());
        $this->assertSame($repaymentEntry, JournalEntry::with('lines')->where('source_type', 'loan_repayment')->sole()->toArray());
        $this->assertSame($balance, $loan->fresh()->getAttributes());
        $this->assertSame($payment, PledgePayment::sole()->getAttributes());
        $this->assertSame($texts, SmsLog::count());
    }

    public function test_harvest_money_that_is_on_no_pledge_can_be_corrected_without_choosing_a_harvest(): void
    {
        $t = $this->record(['type' => 'Other', 'account_id' => $this->a['4700']->id, 'amount' => '75.00']);
        $t->update(['type' => 'Harvest']);   // as older records are: harvest money linked to nothing
        $texts = SmsLog::count();

        $this->move($t, '4300');

        $this->assertSame([['1100', 75.0, 0.0], ['4300', 0.0, 75.0]], $this->posted($t));
        $this->assertSame([0, $texts], [PledgePayment::count(), SmsLog::count()]);
    }

    public function test_the_money_stays_on_the_cash_account_it_came_in_as(): void
    {
        $t = $this->offering(['cash_account_id' => $this->a['1536']->id]);

        // blank and absent both mean "keep it"
        $this->move($t, '4102', ['cash_account_id' => '']);
        $this->assertSame([['1536', 100.0, 0.0], ['4102', 0.0, 100.0]], $this->posted($t));

        $form = $this->form($t, ['account_id' => (string) $this->a['4103']->id]);
        unset($form['cash_account_id']);
        $this->actingAs($this->admin)->put(route('finance.update', $t), $form)->assertSessionHasNoErrors();
        $this->assertSame([['1536', 100.0, 0.0], ['4103', 0.0, 100.0]], $this->posted($t));
    }

    public function test_an_expense_can_be_moved_to_another_expense_account(): void
    {
        $t = $this->record(['type' => 'Expense', 'category' => 'Expense', 'account_id' => $this->a['5201']->id, 'member_id' => null]);

        $this->move($t, '5307');

        $this->assertSame([['5307', 100.0, 0.0], ['1100', 0.0, 100.0]], $this->posted($t));
    }

    /** Equipment bought, recorded the usual way: category Asset, money going out. */
    private function assetPurchase(): Transaction
    {
        return $this->record(['type' => 'Expense', 'category' => 'Asset', 'direction' => 'out', 'account_id' => $this->a['1410']->id, 'member_id' => null]);
    }

    public function test_money_on_an_asset_account_keeps_it_or_moves_to_another(): void
    {
        $t = $this->assetPurchase();

        $this->submit($t, ['description' => 'Two laptops'])->assertSessionHasNoErrors();
        $this->assertSame((int) $this->a['1410']->id, (int) $t->fresh()->account_id);

        $this->move($t, '1420');
        $this->assertSame([['1420', 100.0, 0.0], ['1100', 0.0, 100.0]], $this->posted($t));
    }

    public function test_changing_the_account_and_other_fields_saves_as_an_edit_does_using_the_new_account(): void
    {
        $harvest = $this->mispostedHarvest();
        $texts = SmsLog::count();

        $this->move($harvest, '4300', ['amount' => '250.00']);

        $this->assertSame([['1100', 250.0, 0.0], ['4300', 0.0, 250.0]], $this->posted($harvest));
        $this->assertSame('250.00', (string) PledgePayment::sole()->amount);
        $this->assertSame($texts + 1, SmsLog::count());   // the usual correction text
    }

    public static function wrongAccounts(): array
    {
        return [
            'income to expense'   => ['Income', '4200', '5201'],
            'income to asset'     => ['Income', '4200', '1410'],
            'income to liability' => ['Income', '4200', '2100'],
            'income to cash'      => ['Income', '4200', '1100'],
            'expense to income'   => ['Expense', '5201', '4300'],
            'expense to asset'    => ['Expense', '5201', '1410'],
        ];
    }

    #[DataProvider('wrongAccounts')]
    public function test_an_account_of_the_wrong_kind_is_refused_and_nothing_is_saved(string $category, string $from, string $to): void
    {
        $t = $this->record($category === 'Income' ? [] : ['type' => 'Expense', 'category' => 'Expense', 'account_id' => $this->a[$from]->id, 'member_id' => null]);
        $before = $this->everything();

        // alone, and together with another change
        foreach ([[], ['amount' => '999.00', 'description' => 'Changed too']] as $more) {
            $this->submit($t, ['account_id' => (string) $this->a[$to]->id] + $more)
                ->assertRedirect(route('finance.edit', $t))->assertSessionHasErrors('account_id');
            $this->assertStringContainsString('Nothing was saved.', session('errors')->first('account_id'));
            $this->assertSame($before, $this->everything());
        }
    }

    public function test_the_refusal_says_why_and_shows_under_the_field(): void
    {
        $t = $this->record();

        $message = 'An income transaction must post to an Income account. 5201 — General Expense is not one. Nothing was saved.';

        $this->submit($t, ['account_id' => (string) $this->a['5201']->id])->assertSessionHasErrors(['account_id' => $message]);
        $this->followingRedirects();   // as the browser does: back to the form
        $this->submit($t, ['account_id' => (string) $this->a['5201']->id])->assertOk()->assertSee(self::HELP)->assertSee($message);
    }

    public function test_a_blank_or_unknown_account_is_refused(): void
    {
        $t = $this->record();
        $before = $this->everything();

        foreach (['', '999999'] as $value) {
            $this->submit($t, ['account_id' => $value])->assertSessionHasErrors('account_id');
        }
        $this->assertSame($before, $this->everything());
    }

    public function test_an_unchanged_save_changes_nothing(): void
    {
        $plain = $this->record(['description' => "Two lines\r\nof notes"]);
        $harvest = $this->mispostedHarvest();
        $this->travel(1)->hours();
        $before = $this->everything();

        foreach ([$plain, $harvest] as $t) {
            $this->submit($t)->assertSessionHasNoErrors()->assertRedirect(route('finance.show', $t));
        }

        $this->assertSame($before, $this->everything());
    }

    public function test_saving_still_restores_a_ledger_entry_that_has_gone_missing_or_wrong(): void
    {
        $t = $this->record();
        $entry = JournalEntry::where('source_type', 'transaction')->sole();
        $entry->lines()->where('credit', '>', 0)->update(['account_id' => $this->a['4500']->id]);

        $this->submit($t)->assertSessionHasNoErrors();

        $this->assertSame([['1100', 100.0, 0.0], ['4200', 0.0, 100.0]], $this->posted($t));
    }

    private function page(Transaction $transaction): DOMXPath
    {
        $html = $this->actingAs($this->admin)->get(route('finance.edit', $transaction))->assertOk()->assertSee(self::HELP)->getContent();
        $document = new DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>' . $html);
        libxml_clear_errors();

        return new DOMXPath($document);
    }

    /** @return list<string> the account codes offered, by option group */
    private function offered(DOMXPath $page, string $group): array
    {
        return array_map(fn ($o) => strtok($o->textContent, ' '),
            iterator_to_array($page->query("//select[@name='account_id']/optgroup[@label='{$group}']/option")));
    }

    public function test_the_edit_page_offers_the_accounts_grouped_with_the_current_one_chosen(): void
    {
        $page = $this->page($this->record());

        $selected = $page->query("//select[@name='account_id']//option[@selected]");
        $this->assertSame([1, (string) $this->a['4200']->id], [$selected->length, $selected->item(0)->getAttribute('value')]);
        $this->assertSame(['4200'], $this->offered($page, 'INCOME'));   // a Tithe's account
        $this->assertSame([], $this->offered($page, 'EXPENSES'));
        $this->assertSame([], $this->offered($page, 'Asset accounts'));
    }

    public function test_the_edit_page_keeps_an_asset_account_chosen(): void
    {
        $page = $this->page($this->assetPurchase());

        $selected = $page->query("//select[@name='account_id']//option[@selected]");
        $this->assertSame([1, (string) $this->a['1410']->id], [$selected->length, $selected->item(0)->getAttribute('value')]);
        $this->assertContains('1420', $this->offered($page, 'Asset accounts'));
    }

    public function test_only_the_roles_that_can_edit_finance_can_change_the_account(): void
    {
        $t = $this->offering();
        $before = $this->everything();
        $allowed = [];

        foreach (Role::orderBy('name')->get() as $role) {
            $user = User::factory()->create()->assignRole($role);
            if ($role->hasPermissionTo('edit finance')) {
                $allowed[] = $role->name;
                continue;
            }
            $this->actingAs($user)->get(route('finance.edit', $t))->assertForbidden();
            $this->submit($t, ['account_id' => (string) $this->a['4102']->id], $user)->assertForbidden();
        }

        $this->assertSame(['Finance Officer', 'Super Admin'], $allowed);
        $this->assertSame($before, $this->everything());

        $officer = User::factory()->create()->assignRole('Finance Officer');
        $this->submit($t, ['account_id' => (string) $this->a['4102']->id], $officer)->assertSessionHasNoErrors();
        $this->assertSame((int) $this->a['4102']->id, (int) $t->fresh()->account_id);
    }
}
