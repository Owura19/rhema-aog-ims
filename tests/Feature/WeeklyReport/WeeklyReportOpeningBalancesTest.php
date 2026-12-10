<?php

namespace Tests\Feature\WeeklyReport;

use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\Transaction;
use App\Models\User;
use App\Services\LedgerService;
use App\Services\TransactionLedger;
use App\Services\WeeklyReport\WeeklyAnalysis;
use App\Services\WeeklyReport\WeeklyReport;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Finance → Opening Balances: the cash and bank accounts' balances brought forward. */
class WeeklyReportOpeningBalancesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    /** @var array<string, Account> by code */
    private array $a = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = User::factory()->create()->assignRole('Super Admin');

        $this->account('1000', 'CURRENT ASSETS', 'Asset', null, true);
        foreach (['1100' => 'Cash on Hand', '1523' => 'AKRB (51)', '1527' => 'Tithe on Tithe', '1536' => 'Harvest'] as $code => $name) {
            $this->account((string) $code, $name, 'Asset', '1000');
        }
        $this->account('3000', 'EQUITY', 'Equity', null, true);
        $this->account('1410', 'Computers', 'Asset');
        $this->account('4200', 'Tithe', 'Income');
        $this->account('5201', 'General Expense', 'Expense');
    }

    private function account(string $code, string $name, string $type, ?string $parent = null, bool $group = false): void
    {
        $this->a[$code] = Account::create([
            'code' => $code, 'name' => $name, 'type' => $type, 'parent_id' => $parent ? $this->a[$parent]->id : null,
            'is_group' => $group, 'is_active' => true, 'sort_order' => (int) $code,
        ]);
    }

    /** @param array<string, string|null> $amounts account code => what was typed */
    private function save(array $amounts, string $asAt = '2026-10-04'): TestResponse
    {
        $byId = [];
        foreach ($amounts as $code => $amount) {
            $byId[$this->a[$code]->id] = $amount;
        }

        return $this->actingAs($this->admin)->put(route('finance.opening-balances.update'), ['as_at' => $asAt, 'amounts' => $byId]);
    }

    /** @return list<array{string, string, string, string}> [account code, debit, credit, date] of every opening entry */
    private function openingLines(): array
    {
        return DB::table('journal_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('e.source_type', 'opening_balance')
            ->orderBy('e.source_id')->orderByDesc('l.debit')
            ->get(['a.code', 'l.debit', 'l.credit', 'e.entry_date'])
            ->map(fn ($r) => [$r->code, $r->debit, $r->credit, substr($r->entry_date, 0, 10)])->all();
    }

    /** Every ledger entry and transaction that is not an opening balance. */
    private function everythingElse(): array
    {
        $entries = JournalEntry::with('lines')->where(fn ($q) => $q->whereNull('source_type')->orWhere('source_type', '!=', 'opening_balance'))->orderBy('id')->get();

        return [$entries->toArray(), DB::table('transactions')->orderBy('id')->get()->toJson()];
    }

    private function someActivity(): void
    {
        foreach ([['4200', 'Income', '500.00'], ['5201', 'Expense', '120.00']] as [$code, $category, $amount]) {
            $tx = Transaction::create([
                'type' => 'Other', 'category' => $category, 'account_id' => $this->a[$code]->id, 'amount' => $amount,
                'transaction_date' => '2026-10-07', 'payment_method' => 'Cash', 'status' => 'Confirmed',
            ]);
            app(TransactionLedger::class)->repost($tx, $this->a['1523']->id);
        }
        app(LedgerService::class)->postEntry([
            ['account_id' => $this->a['1523']->id, 'debit' => 50, 'credit' => 0],
            ['account_id' => $this->a['1100']->id, 'debit' => 0, 'credit' => 50],
        ], '2026-10-06', 'Banking', 'bank_transfer');
    }

    public function test_the_screen_lists_the_cash_and_bank_accounts_with_one_date(): void
    {
        $page = $this->actingAs($this->admin)->get(route('finance.opening-balances'))->assertOk()
            ->assertSeeInOrder(['As at', 'name="as_at"', '1100 — Cash on Hand', '1523 — AKRB (51)', '1527 — Tithe on Tithe', '1536 — Harvest'], false)
            ->assertDontSee('1410 — Computers')->assertDontSee('CURRENT ASSETS —');

        $this->assertSame(4, substr_count($page->getContent(), 'name="amounts['));
        $this->actingAs($this->admin)->get(route('finance.reports-hub'))->assertSee(route('finance.opening-balances'));
    }

    public function test_saving_debits_each_account_and_credits_opening_balance_equity(): void
    {
        $this->save(['1100' => '250.00', '1523' => '12345.67', '1527' => '0', '1536' => ''])
            ->assertRedirect(route('finance.opening-balances'))->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Opening balances saved: 2 added, 0 changed, 0 removed.');

        $this->assertSame([
            ['1100', '250.00', '0.00', '2026-10-04'], ['3200', '0.00', '250.00', '2026-10-04'],
            ['1523', '12345.67', '0.00', '2026-10-04'], ['3200', '0.00', '12345.67', '2026-10-04'],
        ], $this->openingLines());

        $equity = Account::where('code', '3200')->sole();
        $this->assertSame(['Equity', 'Opening Balance Equity', $this->a['3000']->id], [$equity->type, $equity->name, $equity->parent_id]);
        $entries = JournalEntry::with('lines')->where('source_type', 'opening_balance')->get();
        $this->assertEqualsCanonicalizing([$this->a['1100']->id, $this->a['1523']->id], $entries->pluck('source_id')->all());
        foreach ($entries as $entry) {
            $this->assertTrue($entry->is_balanced);
            $this->assertSame($this->admin->id, $entry->created_by);
        }

        $this->actingAs($this->admin)->get(route('finance.opening-balances'))
            ->assertSee('value="12345.67"', false)->assertSee('12,345.67')->assertSee('as at 04 Oct 2026')->assertSee('value="2026-10-04"', false);
    }

    public function test_saving_again_corrects_the_entry_without_duplicating_it(): void
    {
        $this->save(['1100' => '250', '1523' => '100']);
        $first = JournalEntry::where('source_type', 'opening_balance')->orderBy('id')->pluck('reference', 'id')->all();

        // Unchanged: nothing is rewritten.
        $lineIds = DB::table('journal_lines')->orderBy('id')->pluck('id')->all();
        $this->save(['1100' => '250.00', '1523' => '100.00'])->assertSessionHas('success', 'Opening balances saved: 0 added, 0 changed, 0 removed.');
        $this->assertSame($lineIds, DB::table('journal_lines')->orderBy('id')->pluck('id')->all());

        $this->save(['1100' => '300.05', '1523' => '100'])->assertSessionHas('success', 'Opening balances saved: 0 added, 1 changed, 0 removed.');
        $this->save(['1100' => '300.05', '1523' => '100'], '2026-09-27')->assertSessionHas('success', 'Opening balances saved: 0 added, 2 changed, 0 removed.');

        $this->assertSame($first, JournalEntry::where('source_type', 'opening_balance')->orderBy('id')->pluck('reference', 'id')->all());
        $this->assertSame([
            ['1100', '300.05', '0.00', '2026-09-27'], ['3200', '0.00', '300.05', '2026-09-27'],
            ['1523', '100.00', '0.00', '2026-09-27'], ['3200', '0.00', '100.00', '2026-09-27'],
        ], $this->openingLines());
        $this->assertSame(1, Account::where('code', '3200')->count());
    }

    #[DataProvider('nothing')]
    public function test_changing_a_saved_amount_to_zero_or_blank_removes_its_entry(?string $typed): void
    {
        $this->save(['1100' => '250', '1523' => '100']);

        $this->save(['1100' => $typed, '1523' => '100'])->assertSessionHas('success', 'Opening balances saved: 0 added, 0 changed, 1 removed.');

        $this->assertSame([['1523', '100.00', '0.00', '2026-10-04'], ['3200', '0.00', '100.00', '2026-10-04']], $this->openingLines());
        $this->assertSame(2, DB::table('journal_lines')->count());
    }

    public static function nothing(): array
    {
        return ['zero' => ['0'], 'zero with pesewas' => ['0.00'], 'blank' => [''], 'null' => [null]];
    }

    public function test_zero_everywhere_posts_nothing_and_creates_no_account(): void
    {
        $this->save(['1100' => '0', '1523' => ''])->assertSessionHasNoErrors();

        $this->assertSame(0, JournalEntry::count());
        $this->assertSame(0, Account::where('code', '3200')->count());
    }

    public function test_an_account_that_is_not_sent_keeps_its_balance(): void
    {
        $this->save(['1100' => '250', '1523' => '100']);

        $this->save(['1523' => '110'], '2026-10-04');

        $this->assertSame(['250.00', '110.00'], array_values(array_column(array_filter($this->openingLines(), fn ($l) => $l[0] !== '3200'), 1)));
    }

    public function test_it_never_touches_other_entries(): void
    {
        $this->someActivity();
        $before = $this->everythingElse();

        $this->save(['1100' => '250', '1523' => '100']);
        $this->save(['1100' => '0', '1523' => '175']);

        $this->assertEquals($before, $this->everythingElse());
    }

    public function test_an_opening_entry_made_elsewhere_is_not_doubled(): void
    {
        app(LedgerService::class)->postEntry([
            ['account_id' => $this->a['1523']->id, 'debit' => 80, 'credit' => 0],
            ['account_id' => $this->a['4200']->id, 'debit' => 0, 'credit' => 80],
        ], '2026-10-01', 'Opening, by other means', 'opening_balance');

        $this->save(['1100' => '5', '1523' => '100'])->assertSessionHasErrors("amounts.{$this->a['1523']->id}");

        $this->assertSame(1, JournalEntry::count());   // nothing at all was saved
    }

    public function test_the_weekly_report_is_the_same_before_and_after(): void
    {
        $this->someActivity();
        $build = function () {
            $report = app(WeeklyReport::class)->build('2026-10-05', '2026-10-11');

            return [$report, app(WeeklyAnalysis::class)->build($report)];
        };
        $before = $build();
        $this->assertSame([500.0, 120.0], [$before[0]['total_receipts'], $before[0]['total_payments']]);

        // Dated inside the week, where it would show if it were counted.
        $this->save(['1100' => '250', '1523' => '9999.99', '1536' => '40'], '2026-10-07')->assertSessionHasNoErrors();

        $this->assertSame($before, $build());
        $this->save(['1523' => '1'], '2026-10-04');
        $this->assertSame($before, $build());
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function badInput(): array
    {
        return [
            'no date'          => [['as_at' => ''], 'as_at'],
            'not a date'       => [['as_at' => 'last week'], 'as_at'],
            'negative'         => [['amount' => '-1'], 'amount'],
            'not a number'     => [['amount' => 'ten'], 'amount'],
            'three decimals'   => [['amount' => '1.005'], 'amount'],
            'far too large'    => [['amount' => '100000000000'], 'amount'],
        ];
    }

    #[DataProvider('badInput')]
    public function test_bad_input_is_refused_and_nothing_is_saved(array $bad, string $field): void
    {
        $this->save(['1100' => '10', '1523' => $bad['amount'] ?? '10'], $bad['as_at'] ?? '2026-10-04')
            ->assertSessionHasErrors($field === 'amount' ? "amounts.{$this->a['1523']->id}" : $field);

        $this->assertSame(0, JournalEntry::count());
    }

    public function test_only_cash_and_bank_accounts_can_be_given_a_balance(): void
    {
        foreach (['4200', '1410', '1000'] as $code) {
            $this->save([$code => '10'])->assertSessionHasErrors('amounts');
        }

        $this->assertSame(0, JournalEntry::count());
    }

    public function test_every_other_role_is_forbidden_even_with_all_finance_permissions(): void
    {
        $others = Role::where('name', '!=', 'Super Admin')->pluck('name');
        $this->assertContains('Finance Officer', $others);
        $users = $others->map(fn (string $role) => User::factory()->create()->assignRole($role));
        $users->push(User::factory()->create()->givePermissionTo(Permission::all()));

        foreach ($users as $user) {
            $this->actingAs($user)->get(route('finance.opening-balances'))->assertForbidden();
            $this->actingAs($user)->put(route('finance.opening-balances.update'), ['as_at' => '2026-10-04', 'amounts' => [$this->a['1100']->id => '10']])->assertForbidden();
        }
        $officer = User::factory()->create()->assignRole('Finance Officer');
        $this->actingAs($officer)->get(route('finance.reports-hub'))->assertOk()->assertDontSee(route('finance.opening-balances'));
        $this->assertSame(0, JournalEntry::count());
        $this->assertSame(45, Permission::count());
    }

    public function test_guests_are_sent_to_login(): void
    {
        $this->get(route('finance.opening-balances'))->assertRedirect(route('login'));
        $this->put(route('finance.opening-balances.update'))->assertRedirect(route('login'));
    }
}
