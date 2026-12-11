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
use App\Services\Finance\FinanceHistorySurplus;
use App\Services\TransactionLedger;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;

/**
 * Balance Sheet: the imported Jan-Jun 2026 surplus is a memo line under Opening Balance Equity. It is never
 * added into a total, never written anywhere, and appears only when history is imported and the opening balances are in.
 */
class BalanceSheetHistoryMemoTest extends HistoryTestCase
{
    private const MEMO = 'of which: Jan-Jun 2026 surplus, per half-year report (history)';
    private const NOTE = 'Memo only. Taken from the imported half-year report (Jan-Jun 2026, July not covered). No entry has been made and no total on this page changes.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-05 10:00:00'));
    }

    private function cash(): Account
    {
        $group = Account::where('code', '1000')->first() ?? Account::create(['code' => '1000', 'name' => 'CURRENT ASSETS', 'type' => 'Asset',
            'is_group' => true, 'is_active' => true, 'sort_order' => 1000]);

        return Account::where('code', '1100')->first() ?? Account::create(['code' => '1100', 'name' => 'Cash on Hand', 'type' => 'Asset',
            'parent_id' => $group->id, 'is_group' => false, 'is_active' => true, 'sort_order' => 1100]);
    }

    private function openingBalances(string $date = '2026-11-30'): void
    {
        $cash = $this->cash();
        $this->actingAs($this->user('Super Admin'))->put(route('finance.opening-balances.update'), [
            'as_at' => $date, 'amounts' => [$cash->id => '12000.00'],
        ])->assertSessionHasNoErrors();
    }

    private function sheet(?string $asOf = null): TestResponse
    {
        return $this->actingAs($this->user('Finance Officer'))
            ->get(route('finance.balance-sheet', $asOf ? ['as_of' => $asOf] : []))->assertOk();
    }

    /** The four figures the page is built from. */
    private function figures(TestResponse $r): array
    {
        $d = $r->original->getData();

        return [
            'assets' => round($d['totalAssets'], 2), 'liabilities' => round($d['totalLiabilities'], 2),
            'equity' => round($d['totalEquity'], 2), 'balanced' => $d['balanced'],
            'surplus' => round($d['surplus'], 2), 'rows' => $d['equity']->map(fn ($x) => [$x->account->code, round($x->balance, 2)])->all(),
        ];
    }

    private function written(): array
    {
        return [
            'tx' => Transaction::orderBy('id')->get()->toArray(), 'entries' => JournalEntry::orderBy('id')->get()->toArray(),
            'lines' => JournalLine::orderBy('id')->get()->toArray(), 'accounts' => Account::orderBy('id')->get()->toArray(),
            'loans' => [Loan::count(), LoanRepayment::count(), LoanAdjustment::count(), LoanEvent::count()],
            'history' => FinanceHistoryLine::orderBy('id')->get()->toArray(),
        ];
    }

    public function test_totals_are_identical_with_and_without_history_and_the_memo_shows_only_with_it(): void
    {
        $this->openingBalances();
        app(TransactionLedger::class)->repost($this->tx('Tithe', '4200', '500.00', 'Income', '2026-12-01'), $this->cash()->id);

        $without = $this->sheet();
        $before = $this->figures($without);
        $without->assertDontSee(self::MEMO)->assertViewHas('historySurplus', null);
        $this->assertSame(12500.0, $before['assets'] + 0.0);

        $this->importWorkbook();
        $with = $this->sheet();
        $after = $this->figures($with);

        $this->assertSame($before, $after, 'assets, liabilities, equity, balanced, and every equity row are unchanged');
        $with->assertSee(self::MEMO)->assertSee('GHS 3,300.00')->assertSee(self::NOTE)->assertViewHas('historySurplus', 330000);
        $this->assertStringNotContainsString('is part of the opening balance', $with->getContent());
    }

    public function test_the_memo_sits_under_opening_balance_equity_and_is_not_a_total_row(): void
    {
        $this->openingBalances();
        $this->importWorkbook();

        $html = $this->sheet()->getContent();
        $fund = strpos($html, 'Opening Balance Equity');
        $memo = strpos($html, self::MEMO);
        $surplusLine = strpos($html, 'Current Period Surplus');
        $this->assertTrue($fund !== false && $memo > $fund && $memo < $surplusLine);
        $this->assertStringContainsString('class="history-memo"', $html);
    }

    public function test_nothing_is_written_by_importing_or_viewing(): void
    {
        $this->openingBalances();
        $this->importWorkbook();
        $before = $this->written();

        $this->sheet();
        $this->sheet('2026-12-31');

        $this->assertSame($before, $this->written());
    }

    public function test_no_history_means_the_page_is_as_it_is_today(): void
    {
        $this->openingBalances();

        $this->sheet()->assertDontSee('half-year report')->assertViewHas('historySurplus', null);
        $this->assertNull(app(FinanceHistorySurplus::class)->pesewas());
    }

    public function test_before_the_opening_date_there_is_no_memo_and_after_it_there_is(): void
    {
        $this->openingBalances('2026-11-30');
        $this->importWorkbook();

        $this->sheet('2026-11-29')->assertDontSee(self::MEMO)->assertViewHas('historySurplus', null);
        $this->sheet('2026-11-30')->assertSee(self::MEMO);
        $this->sheet('2027-03-01')->assertSee(self::MEMO);
    }

    public function test_the_memo_follows_the_opening_date_that_was_entered_not_a_fixed_one(): void
    {
        $this->openingBalances('2026-10-04');
        $this->importWorkbook();

        $this->sheet('2026-10-03')->assertDontSee(self::MEMO);
        $this->sheet('2026-10-04')->assertSee(self::MEMO);
    }

    public function test_a_replaced_import_shows_only_the_new_surplus(): void
    {
        $this->openingBalances();
        $this->importWorkbook();
        $replacement = $this->csv(['2026,2,income,Tithe,,1000.00' => '2026,2,income,Tithe,,1500.00']);
        $this->importer()->import($replacement, ['income' => 545000, 'expense' => 165000, 'balance' => 380000], true, null, 'Replacement');

        $this->assertSame(FinanceHistoryImport::SUPERSEDED, FinanceHistoryImport::orderBy('id')->first()->status);
        $this->sheet()->assertSee('GHS 3,800.00')->assertDontSee('GHS 3,300.00')->assertViewHas('historySurplus', 380000);
    }

    public function test_the_surplus_equals_the_importer_balance_and_the_workbook_figure(): void
    {
        $parsed = $this->importer()->parse($this->csv());
        $this->importWorkbook();

        $this->assertSame($parsed['balance'], app(FinanceHistorySurplus::class)->pesewas());
        $this->assertSame(330000, app(FinanceHistorySurplus::class)->pesewas());
    }

    public function test_a_deficit_is_a_negative_amount(): void
    {
        $csv = $this->csv(['2026,2,expense,Others,,250.00' => '2026,2,expense,Others,,5250.00']);
        $this->importer()->import($csv, ['income' => 495000, 'expense' => 665000, 'balance' => -170000], false, null, 'Deficit');

        $this->assertSame(-170000, app(FinanceHistorySurplus::class)->pesewas());
    }

    public function test_the_loan_is_unchanged_and_the_balance_check_still_holds_with_a_loan(): void
    {
        $this->openingBalances();
        $liability = Account::where('code', '2100')->first() ?? Account::create(['code' => '2100', 'name' => 'Loan', 'type' => 'Liability',
            'is_group' => false, 'is_active' => true, 'sort_order' => 2100]);
        $this->actingAs($this->user('Finance Officer'))->post(route('loans.store'), [
            'lender' => 'Test Credit Union', 'description' => 'Building loan', 'liability_account_id' => $liability->id,
            'opening_balance' => '5000.00', 'opening_date' => '2026-12-01', 'opening_counter_account_id' => 'opening_equity',
            'repayment_start_date' => '2026-12-01', 'counted_types' => ['Project Offering', 'Harvest', 'Pledge'], 'repayment_source' => 'received',
            'confirmed' => '1',
        ])->assertSessionHasNoErrors();
        $loan = Loan::latest('id')->firstOrFail();
        $snapshot = fn () => [$loan->fresh()->balance(), $loan->fresh()->repaidTotal(), $this->written()];

        $before = $snapshot();
        $without = $this->figures($this->sheet());
        $this->importWorkbook();
        $with = $this->sheet();

        $this->assertSame($without, $this->figures($with));
        $this->assertTrue($this->figures($with)['balanced']);
        $this->assertSame($before[0], $snapshot()[0]);
        $this->assertSame($before[1], $snapshot()[1]);
    }

    public function test_the_page_is_still_for_view_finance_only(): void
    {
        $this->openingBalances();
        $this->importWorkbook();

        $this->actingAs($this->user('Finance Officer'))->get(route('finance.balance-sheet'))->assertOk();
        $this->actingAs($this->user('Member'))->get(route('finance.balance-sheet'))->assertForbidden();
    }
}
