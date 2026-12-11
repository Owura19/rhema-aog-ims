<?php

namespace Tests\Feature\FinanceHistory;

use App\Models\Account;
use App\Models\FinanceHistoryImport;
use App\Models\FinanceHistoryLine;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Loan;
use App\Models\LoanAdjustment;
use App\Models\LoanEvent;
use App\Models\LoanRepayment;
use App\Models\Transaction;
use App\Services\Finance\HistoryReclass;
use App\Services\TransactionLedger;
use App\Services\WeeklyReport\WeeklyAnalysis;
use App\Services\WeeklyReport\WeeklyReport;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;

/**
 * The reclassification entry: Dr 3200 Opening Balance Equity / Cr 3100 Accumulated Fund for the imported Jan-Jun 2026
 * surplus. Test database only: nothing here can post to a real one.
 */
class HistoryReclassTest extends HistoryTestCase
{
    private const SURPLUS = '3,300.00';   // the fixture workbook's balance (330000 pesewas)

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-05 10:00:00'));

        // The live shape: 3000 EQUITY group, 3100 Accumulated Fund (postable, active)
        $group = Account::create(['code' => '3000', 'name' => 'EQUITY', 'type' => 'Equity', 'is_group' => true, 'is_active' => true, 'sort_order' => 3000]);
        Account::create(['code' => '3100', 'name' => 'Accumulated Fund', 'type' => 'Equity', 'parent_id' => $group->id, 'is_group' => false, 'is_active' => true, 'sort_order' => 3010]);
    }

    // ── helpers ───────────────────────────────────────────────

    private function cash(): Account
    {
        $group = Account::where('code', '1000')->first() ?? Account::create(['code' => '1000', 'name' => 'CURRENT ASSETS', 'type' => 'Asset',
            'is_group' => true, 'is_active' => true, 'sort_order' => 1000]);

        return Account::where('code', '1100')->first() ?? Account::create(['code' => '1100', 'name' => 'Cash on Hand', 'type' => 'Asset',
            'parent_id' => $group->id, 'is_group' => false, 'is_active' => true, 'sort_order' => 1100]);
    }

    private function openingBalances(string $date = '2026-11-30'): void
    {
        $this->actingAs($this->user('Super Admin'))->put(route('finance.opening-balances.update'), [
            'as_at' => $date, 'amounts' => [$this->cash()->id => '12000.00'],
        ])->assertSessionHasNoErrors();
    }

    /** Opening balances, history imported and one live receipt: the state the live system is in. */
    private function ready(): void
    {
        $this->openingBalances();
        app(TransactionLedger::class)->repost($this->tx('Tithe', '4101', '500.00', 'Income', '2026-12-01'), $this->cash()->id);
        $this->importWorkbook();
    }

    private function admin(): static
    {
        return $this->actingAs($this->user('Super Admin'));
    }

    private function postReclass(string $amount = self::SURPLUS): TestResponse
    {
        return $this->admin()->post(route('finance.history.reclass'), ['amount' => $amount]);
    }

    private function reverseReclass(string $amount = self::SURPLUS): TestResponse
    {
        return $this->admin()->post(route('finance.history.reclass.reverse'), ['amount' => $amount]);
    }

    private function sheet(?string $asOf = null): TestResponse
    {
        return $this->actingAs($this->user('Finance Officer'))->get(route('finance.balance-sheet', $asOf ? ['as_of' => $asOf] : []))->assertOk();
    }

    /** The four totals, the surplus line and every equity row, as the Balance Sheet is built. */
    private function totals(TestResponse $r): array
    {
        $d = $r->original->getData();

        return ['assets' => round($d['totalAssets'], 2), 'liabilities' => round($d['totalLiabilities'], 2), 'equity' => round($d['totalEquity'], 2),
            'balanced' => $d['balanced'], 'surplus' => round($d['surplus'], 2)];
    }

    private function equityRows(TestResponse $r): array
    {
        return $r->original->getData()['equity']->mapWithKeys(fn ($x) => [$x->account->code => round($x->balance, 2)])->all();
    }

    private function loanState(): array
    {
        return [
            'loans' => Loan::orderBy('id')->get()->toArray(), 'repayments' => LoanRepayment::orderBy('id')->get()->toArray(),
            'adjustments' => LoanAdjustment::orderBy('id')->get()->toArray(), 'events' => LoanEvent::orderBy('id')->get()->toArray(),
            'balance' => Loan::orderBy('id')->get()->map(fn (Loan $l) => [$l->balance(), $l->repaidTotal(), $l->owedTotal()])->all(),
        ];
    }

    private function makeLoan(): void
    {
        $liability = Account::where('code', '2100')->first() ?? Account::create(['code' => '2100', 'name' => 'Loan', 'type' => 'Liability',
            'is_group' => false, 'is_active' => true, 'sort_order' => 2100]);
        $this->admin()->post(route('loans.store'), [
            'lender' => 'Test Credit Union', 'description' => 'Building loan', 'liability_account_id' => $liability->id,
            'opening_balance' => '5000.00', 'opening_date' => '2026-12-01', 'opening_counter_account_id' => 'opening_equity',
            'repayment_start_date' => '2026-12-01', 'counted_types' => ['Project Offering', 'Harvest', 'Pledge'], 'repayment_source' => 'received',
            'confirmed' => '1',
        ])->assertSessionHasNoErrors();
    }

    private function entries(): int
    {
        return JournalEntry::count();
    }

    // ── the entry itself ──────────────────────────────────────

    public function test_it_posts_one_entry_dr_3200_cr_3100_dated_like_the_opening_balances(): void
    {
        $this->ready();
        [$entries, $lines] = [JournalEntry::count(), JournalLine::count()];

        $this->postReclass()->assertRedirect(route('finance.history'))->assertSessionHasNoErrors();

        $entry = JournalEntry::where('source_type', HistoryReclass::SOURCE)->sole();
        $this->assertSame($entries + 1, JournalEntry::count());
        $this->assertSame($lines + 2, JournalLine::count());
        $this->assertSame('2026-11-30', $entry->entry_date->toDateString());
        $this->assertSame(FinanceHistoryImport::active()->sole()->id, (int) $entry->source_id);
        $this->assertMatchesRegularExpression('/^JE-\d{5}$/', $entry->reference);
        $this->assertSame(JournalEntry::max('id'), $entry->id);

        $debit = $entry->lines->firstWhere('account_id', Account::where('code', '3200')->value('id'));
        $credit = $entry->lines->firstWhere('account_id', Account::where('code', '3100')->value('id'));
        $this->assertEquals([3300.0, 0.0], [(float) $debit->debit, (float) $debit->credit]);
        $this->assertEquals([0.0, 3300.0], [(float) $credit->debit, (float) $credit->credit]);
        $this->assertTrue($entry->is_balanced);
    }

    public function test_the_four_totals_and_the_balanced_check_are_unchanged_and_3200_and_3100_move_by_exactly_the_amount(): void
    {
        $this->ready();
        $before = $this->sheet();
        $totalsBefore = $this->totals($before);
        $rowsBefore = $this->equityRows($before);
        $this->assertTrue($totalsBefore["balanced"]);

        $this->postReclass()->assertRedirect(route('finance.history'))->assertSessionHasNoErrors();

        $after = $this->sheet();
        $this->assertSame($totalsBefore, $this->totals($after), 'assets, liabilities, total equity, balanced and Current Period Surplus');
        $rowsAfter = $this->equityRows($after);
        $this->assertEquals($rowsBefore['3200'] - 3300.0, $rowsAfter['3200']);
        $this->assertEquals(3300.0, $rowsAfter['3100']);
        $this->assertArrayNotHasKey('3100', $rowsBefore);
        $after->assertSee('Accumulated Fund')->assertSee('GHS 3,300.00');
    }

    public function test_the_loan_tables_and_loan_balance_are_identical(): void
    {
        $this->ready();
        $this->makeLoan();
        $before = $this->loanState();
        $this->assertNotEmpty($before['loans']);

        $this->postReclass()->assertSessionHasNoErrors();
        $this->assertSame($before, $this->loanState(), 'after posting');

        $this->reverseReclass()->assertSessionHasNoErrors();
        $this->assertSame($before, $this->loanState(), 'after the reversal');
        $this->assertTrue($this->totals($this->sheet())['balanced']);
    }

    public function test_the_weekly_report_totals_and_rows_are_identical(): void
    {
        $this->ready();
        $run = function () {
            $report = app(WeeklyReport::class)->build('2026-11-01', '2026-12-31');

            return [$report, app(WeeklyAnalysis::class)->build($report)];
        };
        $before = $run();

        $this->postReclass()->assertSessionHasNoErrors();
        $this->assertEquals($before, $run(), 'after posting');
        $this->reverseReclass()->assertSessionHasNoErrors();
        $this->assertEquals($before, $run(), 'after the reversal');
    }

    public function test_the_trial_balance_stays_balanced_and_shows_the_entry(): void
    {
        $this->ready();
        $this->postReclass()->assertSessionHasNoErrors();

        $r = $this->actingAs($this->user('Finance Officer'))->get(route('finance.trial-balance'))->assertOk();
        $this->assertTrue($r->original->getData()['balanced']);
        $this->assertEquals($r->original->getData()['totalDebit'], $r->original->getData()['totalCredit']);
    }

    public function test_only_the_equity_accounts_are_touched(): void
    {
        $this->ready();
        $this->postReclass();

        $entry = JournalEntry::where('source_type', HistoryReclass::SOURCE)->sole();
        $types = Account::whereIn('id', $entry->lines->pluck('account_id'))->pluck('type')->unique()->all();
        $this->assertSame(['Equity'], $types);
        $this->assertSame(0, Transaction::where('amount', 3300)->count());
    }

    // ── refusals ─────────────────────────────────────────────

    public function test_a_second_post_is_refused(): void
    {
        $this->ready();
        $this->postReclass()->assertSessionHasNoErrors();
        $count = $this->entries();

        $this->postReclass()->assertSessionHasErrors('reclass');
        $this->assertSame($count, $this->entries());
    }

    public function test_a_typed_amount_that_does_not_match_is_refused_and_nothing_is_posted(): void
    {
        $this->ready();
        $count = $this->entries();

        foreach (['3,300.01', '3299.99', '330000', 'abc', ''] as $typed) {
            $this->postReclass($typed)->assertSessionHasErrors('amount');
        }
        $this->assertSame($count, $this->entries());
        $this->assertNull(app(HistoryReclass::class)->active());

        $this->postReclass('3300')->assertSessionHasNoErrors();   // 3300 = 3,300.00
    }

    public function test_nothing_is_posted_without_history_a_surplus_or_opening_balances(): void
    {
        // no import
        $this->openingBalances();
        $count = $this->entries();
        $this->postReclass()->assertSessionHasErrors('reclass');
        $this->assertSame($count, $this->entries());

        // no opening balances
        $this->importWorkbook();
        JournalEntry::where('source_type', 'opening_balance')->each(function ($e) {
            $e->lines()->delete();
            $e->delete();
        });
        $count = $this->entries();
        $this->postReclass()->assertSessionHasErrors('reclass');
        $this->assertSame($count, $this->entries());
    }

    public function test_a_deficit_is_refused(): void
    {
        $this->openingBalances();
        $csv = $this->csv(['2026,2,expense,Others,,250.00' => '2026,2,expense,Others,,5250.00']);
        $this->importer()->import($csv, ['income' => 495000, 'expense' => 665000, 'balance' => -170000], false, null, 'Deficit');
        $count = $this->entries();

        $this->postReclass('-1,700.00')->assertSessionHasErrors('reclass');
        $this->assertSame($count, $this->entries());
    }

    public function test_an_account_3100_that_cannot_be_posted_to_is_refused(): void
    {
        $this->ready();
        $fund = Account::where('code', '3100')->sole();
        $count = $this->entries();

        foreach ([['is_group' => true], ['is_active' => false], ['type' => 'Asset']] as $change) {
            $fund->update($change);
            $this->postReclass()->assertSessionHasErrors('reclass');
            $this->assertSame($count, $this->entries());
            $fund->refresh()->update(['is_group' => false, 'is_active' => true, 'type' => 'Equity']);
        }
    }

    public function test_a_missing_3100_is_created_as_an_equity_account(): void
    {
        $this->ready();
        Account::where('code', '3100')->delete();

        $this->postReclass()->assertSessionHasNoErrors();

        $fund = Account::where('code', '3100')->sole();
        $this->assertSame(['Equity', false, true], [$fund->type, (bool) $fund->is_group, (bool) $fund->is_active]);
        $this->assertSame(Account::where('code', '3000')->value('id'), $fund->parent_id);
    }

    public function test_only_a_super_admin_can_post_or_reverse_or_see_the_section(): void
    {
        $this->ready();
        $count = $this->entries();

        foreach (['Finance Officer', 'Office Staff', 'Pastor', 'HOD'] as $role) {
            $user = $this->user($role);
            $this->actingAs($user)->post(route('finance.history.reclass'), ['amount' => self::SURPLUS])->assertForbidden();
            $this->actingAs($user)->post(route('finance.history.reclass.reverse'), ['amount' => self::SURPLUS])->assertForbidden();
            $this->actingAs($user)->get(route('finance.history'))->assertForbidden();
        }
        $this->assertSame($count, $this->entries());
        $this->admin()->get(route('finance.history'))->assertOk()->assertSee('Reclassify the Jan–Jun 2026 surplus');
    }

    // ── the screen ───────────────────────────────────────────

    public function test_the_screen_shows_before_and_after_balances_and_the_date_before_anything_is_posted(): void
    {
        $this->ready();
        $before = $this->equityRows($this->sheet());
        $count = $this->entries();

        $page = $this->admin()->get(route('finance.history'))->assertOk();
        $page->assertSee('Type the amount to confirm (GHS)')->assertSee('Post the entry')
            ->assertSee('GHS ' . number_format($before['3200'], 2))
            ->assertSee('GHS ' . number_format($before['3200'] - 3300, 2))
            ->assertSee('GHS 0.00')->assertSee('GHS 3,300.00')->assertSee('30 Nov 2026')
            ->assertDontSee('Reverse the entry');
        $this->assertSame($count, $this->entries(), 'looking at the screen posts nothing');
    }

    public function test_the_screen_shows_the_posted_entry_and_a_reversal_form(): void
    {
        $this->ready();
        $this->postReclass();

        $this->admin()->get(route('finance.history'))->assertOk()->assertSee('Posted:')->assertSee('Reverse the entry')
            ->assertDontSee('Post the entry')->assertDontSee('data-reclass-warning', false);
    }

    // ── the Balance Sheet memo ───────────────────────────────

    public function test_the_memo_is_hidden_once_posted_and_shown_again_after_a_reversal(): void
    {
        $this->ready();
        $memo = 'of which: Jan-Jun 2026 surplus, per half-year report (history)';

        $this->sheet()->assertSee($memo);
        $this->postReclass();
        $this->sheet()->assertDontSee($memo)->assertViewHas('historySurplus', null);
        $this->reverseReclass();
        $this->sheet()->assertSee($memo);
        $this->assertArrayNotHasKey('3100', $this->equityRows($this->sheet()), 'a reversed entry nets 3100 to zero, so its row disappears');
    }

    public function test_an_as_of_date_before_the_entry_date_is_as_before_and_still_balanced(): void
    {
        $this->ready();
        $before = $this->sheet('2026-11-29');
        $totals = $this->totals($before);
        $rows = $this->equityRows($before);

        $this->postReclass();

        $sheet = $this->sheet('2026-11-29');
        $this->assertSame($totals, $this->totals($sheet));
        $this->assertSame($rows, $this->equityRows($sheet));
        $this->assertTrue($this->totals($sheet)['balanced']);

        // on the day: balanced, the real row, no memo
        $day = $this->sheet('2026-11-30');
        $this->assertTrue($this->totals($day)['balanced']);
        $this->assertEquals(3300.0, $this->equityRows($day)['3100']);
        $day->assertViewHas('historySurplus', null);
    }

    // ── history replaced after posting ───────────────────────

    public function test_replaced_history_does_not_change_the_posted_entry_and_the_screen_warns(): void
    {
        $this->ready();
        $this->postReclass();
        $entry = JournalEntry::where('source_type', HistoryReclass::SOURCE)->sole()->toArray();
        $lines = JournalLine::where('journal_entry_id', $entry['id'])->orderBy('id')->get()->toArray();
        $rows = $this->equityRows($this->sheet());

        $replacement = $this->csv(['2026,2,income,Tithe,,1000.00' => '2026,2,income,Tithe,,1500.00']);
        $this->importer()->import($replacement, ['income' => 545000, 'expense' => 165000, 'balance' => 380000], true, null, 'Replacement');

        $this->assertSame($entry, JournalEntry::where('source_type', HistoryReclass::SOURCE)->sole()->toArray());
        $this->assertSame($lines, JournalLine::where('journal_entry_id', $entry['id'])->orderBy('id')->get()->toArray());
        $this->assertSame($rows, $this->equityRows($this->sheet()));
        $this->admin()->get(route('finance.history'))->assertSee('data-reclass-warning', false)
            ->assertSee('they now give GHS 3,800.00')->assertSee('the posted entry stays at GHS 3,300.00');
        $this->postReclass('3,800.00')->assertSessionHasErrors('reclass');   // still only one entry
    }

    // ── reversal ─────────────────────────────────────────────

    public function test_a_reversal_nets_the_accounts_to_zero_keeps_both_entries_and_allows_a_new_post(): void
    {
        $this->ready();
        $rowsBefore = $this->equityRows($this->sheet());
        $this->postReclass();
        $original = JournalEntry::where('source_type', HistoryReclass::SOURCE)->sole();

        $this->reverseReclass()->assertSessionHasNoErrors();

        $reversal = JournalEntry::where('source_type', HistoryReclass::REVERSAL)->sole();
        $this->assertSame($original->id, (int) $reversal->source_id);
        $this->assertSame(2, JournalEntry::whereIn('source_type', [HistoryReclass::SOURCE, HistoryReclass::REVERSAL])->count(), 'nothing is deleted');
        $this->assertSame($rowsBefore, $this->equityRows($this->sheet()));
        $this->assertNull(app(HistoryReclass::class)->active());
        $this->assertTrue($this->totals($this->sheet())['balanced']);

        $this->postReclass()->assertSessionHasNoErrors();   // a fresh entry after a reversal
        $this->assertSame(2, JournalEntry::where('source_type', HistoryReclass::SOURCE)->count());
        $this->assertEquals(3300.0, $this->equityRows($this->sheet())['3100']);
    }

    public function test_a_reversal_with_the_wrong_amount_or_nothing_posted_is_refused(): void
    {
        $this->ready();
        $this->reverseReclass()->assertSessionHasErrors('reclass');   // nothing posted yet

        $this->postReclass();
        $count = $this->entries();
        $this->reverseReclass('3,299.00')->assertSessionHasErrors('amount');
        $this->assertSame($count, $this->entries());
    }

    // ── labels, other screens, no side effects ───────────────

    public function test_the_journal_list_and_detail_show_readable_labels(): void
    {
        $this->ready();
        $this->postReclass();
        $this->reverseReclass();
        $entry = JournalEntry::where('source_type', HistoryReclass::SOURCE)->sole();
        $reversal = JournalEntry::where('source_type', HistoryReclass::REVERSAL)->sole();

        $list = $this->admin()->get(route('finance.journals.index'))->assertOk();
        $list->assertSee('History reclassification')->assertSee('History reclassification (reversal)')->assertDontSee('History_reclass');
        $this->admin()->get(route('finance.journals.show', $entry))->assertOk()->assertSee('History reclassification');
        $this->admin()->get(route('finance.journals.show', $reversal))->assertOk()->assertSee('History reclassification (reversal)');
    }

    public function test_the_journal_cannot_delete_it_and_account_3100_cannot_be_deleted_once_posted(): void
    {
        $this->ready();
        $this->postReclass();
        $entry = JournalEntry::where('source_type', HistoryReclass::SOURCE)->sole();

        $this->admin()->delete(route('finance.journals.destroy', $entry));
        $this->assertNotNull(JournalEntry::find($entry->id));
        $this->admin()->delete(route('accounts.destroy', Account::where('code', '3100')->sole()));
        $this->assertNotNull(Account::where('code', '3100')->first());
    }

    public function test_the_account_edit_never_changes_an_accounts_type(): void
    {
        $this->ready();
        $this->postReclass();
        foreach (['3100', '3200'] as $code) {
            $account = Account::where('code', $code)->sole();
            $this->admin()->put(route('accounts.update', $account), ['name' => $account->name, 'type' => 'Asset', 'is_group' => 1]);
            $account->refresh();
            $this->assertSame('Equity', $account->type);
            $this->assertFalse((bool) $account->is_group);
        }
    }

    public function test_history_lines_monthly_report_and_import_are_untouched(): void
    {
        $this->ready();
        $history = FinanceHistoryLine::orderBy('id')->get()->toArray();
        $imports = FinanceHistoryImport::orderBy('id')->get()->toArray();
        $txs = Transaction::orderBy('id')->get()->toArray();

        $this->postReclass();
        $this->reverseReclass();

        $this->assertSame($history, FinanceHistoryLine::orderBy('id')->get()->toArray());
        $this->assertSame($imports, FinanceHistoryImport::orderBy('id')->get()->toArray());
        $this->assertSame($txs, Transaction::orderBy('id')->get()->toArray());
    }
}
