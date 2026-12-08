<?php

namespace Tests\Feature\WeeklyReport;

use App\Models\Account;
use App\Models\Loan;
use App\Models\Transaction;
use App\Models\User;
use App\Services\LedgerService;
use App\Services\Loans\LoanService;
use App\Services\TransactionLedger;
use App\Services\WeeklyReport\WeeklyCover;
use App\Services\WeeklyReport\WeeklyReport;
use Database\Seeders\RolesAndPermissionsSeeder;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The Cover Note: loan repayments have their own line apart from the cash payments, both come
 * off the cash line, and the loan still owed is shown under it. Made-up week: 5-11 October 2026.
 */
class WeeklyReportCoverNoteTest extends TestCase
{
    use RefreshDatabase;

    private const WEEK = ['from' => '2026-10-05', 'to' => '2026-10-11'];
    private const LINE = 'TEMPLE CONSTRUCTION LOAN BALANCE';

    /** @var array<string, Account> by code */
    private array $a = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->account('1000', 'CURRENT ASSETS', 'Asset', null, true);
        $this->account('1100', 'Cash on Hand', 'Asset', '1000');
        $this->account('1536', 'Harvest Account', 'Asset', '1000');
        $this->account('3000', 'EQUITY', 'Equity', null, true);
        $this->account('4200', 'Tithe', 'Income');
        $this->account('4300', 'Harvest', 'Income');
        $this->account('5201', 'General Expense', 'Expense');
    }

    private function account(string $code, string $name, string $type, ?string $parent = null, bool $group = false): void
    {
        $this->a[$code] = Account::create([
            'code' => $code, 'name' => $name, 'type' => $type, 'parent_id' => $parent ? $this->a[$parent]->id : null,
            'is_group' => $group, 'is_active' => true, 'sort_order' => (int) $code,
        ]);
    }

    private function loansPayable(): void
    {
        $this->account('2000', 'LIABILITIES', 'Liability', null, true);
        $this->account('2100', 'Loans Payable', 'Liability', '2000');
    }

    /** A loan owed since 1 January that takes Harvest money from the account it is paid into. */
    private function loan(float $owed): Loan
    {
        $this->loansPayable();
        $service = app(LoanService::class);

        return $service->create([
            'lender' => 'C/U', 'liability_account_id' => $this->a['2100']->id, 'opening_balance' => $owed, 'opening_date' => '2026-01-01',
            'opening_counter_account_id' => $service->openingEquityAccount()->id, 'repayment_start_date' => '2026-01-01',
            'counted_types' => ['Harvest'], 'repayment_source' => Loan::SOURCE_RECEIVED,
        ], User::factory()->create()->id);
    }

    private function tx(string $code, string $amount, string $date = '2026-10-07', string $cash = '1100'): void
    {
        $category = $this->a[$code]->type === 'Income' ? 'Income' : 'Expense';
        $tx = Transaction::create([
            'type' => $code === '4300' ? 'Harvest' : 'Other', 'category' => $category, 'account_id' => $this->a[$code]->id,
            'amount' => $amount, 'transaction_date' => $date, 'payment_method' => 'Cash', 'status' => 'Confirmed',
        ]);
        app(TransactionLedger::class)->repost($tx, $this->a[$cash]->id);
    }

    /** Receipts 1,100.10 and 30.05 of ordinary payments, beside 1,000.10 taken for the loan. */
    private function loanWeek(float $owed = 5000.30): void
    {
        $this->loan($owed);
        $this->tx('4300', '1000.10', cash: '1536');
        $this->tx('4200', '100.00');
        $this->tx('5201', '30.05');
    }

    private function cover(array $week = self::WEEK): array
    {
        return app(WeeklyCover::class)->build(app(WeeklyReport::class)->build($week['from'], $week['to']));
    }

    private function screen(): DOMXPath
    {
        $user = User::factory()->create()->assignRole('Finance Officer');
        $html = $this->actingAs($user)->get(route('finance.weekly-report', self::WEEK))->assertOk()->getContent();
        $document = new DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>' . $html);
        libxml_clear_errors();

        return new DOMXPath($document);
    }

    private function text(DOMXPath $page, string $query): string
    {
        $parts = [];
        foreach ($page->query($query . '/descendant-or-self::text()') as $node) {
            $parts[] = $node->textContent;
        }

        return trim(preg_replace('/\s+/u', ' ', implode(' ', $parts)));
    }

    private function download(): TestResponse
    {
        $user = User::factory()->create()->assignRole('Finance Officer');

        return $this->actingAs($user)->get(route('finance.weekly-report.pdf', self::WEEK))->assertOk();
    }

    /** @return list<string> the words of each PDF page */
    private function pdfPages(TestResponse $response): array
    {
        preg_match_all('~stream\r?\n(.*?)\r?\nendstream~s', $response->getContent(), $streams);
        $pages = [];
        foreach ($streams[1] as $stream) {
            $content = @gzuncompress($stream);
            if ($content === false || ! preg_match('~\bBT\b.*\bET\b~s', $content)) {
                continue;
            }
            preg_match_all('~\[?\(((?:\\\\.|[^\\\\)])*)\)\]?\s*T[Jj]~s', $content, $strings);
            $words = array_map(
                fn (string $s) => mb_convert_encoding(preg_replace_callback('~\\\\(.)~s', fn ($m) => ['n' => "\n", 'r' => "\r", 't' => "\t"][$m[1]] ?? $m[1], $s), 'UTF-8', 'UTF-16BE'),
                $strings[1],
            );
            if ($words) {
                $pages[] = trim(preg_replace('/\s+/u', ' ', implode(' ', $words)));
            }
        }

        return $pages;
    }

    public function test_loan_repayments_have_their_own_line_and_come_off_the_cash(): void
    {
        $this->loanWeek();

        $this->assertSame(
            ['total_receipts' => 1100.1, 'total_payments' => 30.05, 'loan_repayments' => 1000.1, 'balance' => 69.95, 'loan_balance' => 4000.2],
            $this->cover(),
        );
        // the Weekly Returns count them as payments, as before
        $report = app(WeeklyReport::class)->build(self::WEEK['from'], self::WEEK['to']);
        $this->assertSame([1030.15, 69.95], [$report['total_payments'], $report['balance']]);
    }

    public function test_the_cash_figure_is_the_weekly_returns_figure(): void
    {
        $this->loanWeek();   // 1,000.10 taken automatically
        app(LoanService::class)->adjust(Loan::sole(), 'repayment', 40.07, '2026-10-08', 'Paid at the counter', $this->a['1100']->id, User::factory()->create()->id);
        $this->tx('2100', '12.13');   // posted to the loan account by hand

        $report = app(WeeklyReport::class)->build(self::WEEK['from'], self::WEEK['to']);
        $cover = $this->cover();

        $this->assertSame([30.05, 1052.3, 17.75], [$cover['total_payments'], $cover['loan_repayments'], $cover['balance']]);
        $this->assertSame($report['balance'], $cover['balance']);
        // each payment is on one of the two lines, once
        $this->assertSame((int) round($report['total_payments'] * 100), (int) round($cover['total_payments'] * 100) + (int) round($cover['loan_repayments'] * 100));

        $page = $this->screen();
        $returns = $this->text($page, '//*[@id="weekly-returns"]//tfoot');
        $this->assertSame('CASH & CASH EQUIVALENT 17.75', str_replace('GHS ', '', $returns));
        $this->assertStringContainsString('CASH & CASH EQUIVALENT 17.75', $this->text($page, '//*[@id="weekly-cover"]'));
    }

    public function test_a_payment_on_a_loans_own_liability_account_is_a_repayment(): void
    {
        $this->loansPayable();
        $this->account('2150', 'Building Loan', 'Liability', '2000');
        $service = app(LoanService::class);
        $service->create([
            'lender' => 'Bank', 'liability_account_id' => $this->a['2150']->id, 'opening_balance' => 900, 'opening_date' => '2026-01-01',
            'opening_counter_account_id' => $service->openingEquityAccount()->id, 'repayment_start_date' => '2026-01-01',
            'counted_types' => ['Harvest'], 'repayment_source' => Loan::SOURCE_RECEIVED,
        ], User::factory()->create()->id);
        $this->tx('2150', '25.00');
        $this->tx('5201', '30.05');

        $cover = $this->cover();

        $this->assertSame([30.05, 25.0], [$cover['total_payments'], $cover['loan_repayments']]);
    }

    public function test_the_balance_is_as_at_the_to_date(): void
    {
        $this->loanWeek();
        $this->tx('4300', '200.00', '2026-10-11', '1536');   // on the To date: counted
        $this->tx('4300', '300.00', '2026-10-12', '1536');   // after it: not yet

        $this->assertSame(3800.2, $this->cover()['loan_balance']);
        $this->assertSame(30.05, $this->cover()['total_payments']);
        $this->assertSame(3500.2, $this->cover(['from' => '2026-10-12', 'to' => '2026-10-18'])['loan_balance']);
        // the loan page's figure, with no date, is everything to date
        $this->assertSame(3500.2, app(LoanService::class)->ledgerBalance(Loan::sole()));
    }

    public function test_the_screen_and_pdf_show_both_loan_lines_on_one_page(): void
    {
        $this->loanWeek(488000);
        $this->tx('4300', '300.00', '2026-10-12', '1536');

        $page = $this->screen();
        $pages = $this->pdfPages($this->download());

        $figures = 'TOTAL RECEIPT: 1,100.10 LESS: CASH PAYMENTS 30.05 LESS: LOAN REPAYMENTS 1,000.10 CASH & CASH EQUIVALENT 69.95 ' . self::LINE . ' 486,999.90';
        $this->assertStringContainsString($figures, $this->text($page, '//*[@id="weekly-cover"]'));
        $this->assertStringContainsString($figures, $pages[0]);
        $this->assertStringContainsString('AUDITOR', $pages[0]);   // still one page
        $this->assertStringContainsString('BANK DEPOSITS & BALANCES', $pages[1]);
        $this->assertSame(1, substr_count(implode(' ', $pages), self::LINE));

        $style = fn (string $row) => $page->query("//tr[@data-cover='{$row}']/td[2]")->item(0)->getAttribute('style');
        $this->assertSame($style('total_payments'), $style('loan_repayments'));
        $row = fn (string $row) => $page->query("//tr[@data-cover='{$row}']")->item(0)->getAttribute('style');
        $this->assertSame($row('total_payments'), $row('loan_repayments'));
        $this->assertSame($style('balance'), $style('loan_balance'));
        $this->assertStringContainsString('border-bottom:3px double', $style('loan_balance'));
    }

    public function test_a_week_without_repayments_keeps_its_figures(): void
    {
        $this->loansPayable();
        $this->tx('4200', '100.00');
        $this->tx('5201', '30.05');

        $report = app(WeeklyReport::class)->build(self::WEEK['from'], self::WEEK['to']);
        $cover = $this->cover();

        $this->assertSame(
            [$report['total_receipts'], $report['total_payments'], $report['balance']],
            [$cover['total_receipts'], $cover['total_payments'], $cover['balance']],
        );
        $this->assertSame([100.0, 30.05, 69.95], [$cover['total_receipts'], $cover['total_payments'], $cover['balance']]);
        $this->assertNull($cover['loan_repayments']);
    }

    public function test_the_repayments_line_is_hidden_in_a_week_without_repayments(): void
    {
        $this->loan(500);   // still owed, but nothing repaid this week
        $this->tx('4200', '100.00');
        $this->tx('5201', '30.05');

        $page = $this->screen();
        $pdf = implode(' ', $this->pdfPages($this->download()));

        $this->assertNull($this->cover()['loan_repayments']);
        $this->assertCount(0, $page->query('//tr[@data-cover="loan_repayments"]'));
        $this->assertStringNotContainsString('LOAN REPAYMENTS', $this->text($page, '//*[@id="weekly-cover"]'));
        $this->assertStringNotContainsString('LOAN REPAYMENTS', $pdf);
        $this->assertStringContainsString('LESS: CASH PAYMENTS 30.05 CASH & CASH EQUIVALENT 69.95 ' . self::LINE . ' 500.00', $pdf);
    }

    public function test_a_manual_loan_repayment_is_on_the_repayments_line(): void
    {
        $loan = $this->loan(1000);
        app(LoanService::class)->adjust($loan, 'repayment', 40, '2026-10-08', 'Paid at the counter', $this->a['1100']->id, User::factory()->create()->id);

        $cover = $this->cover();

        $this->assertSame([0.0, 40.0, -40.0, 960.0], [$cover['total_payments'], $cover['loan_repayments'], $cover['balance'], $cover['loan_balance']]);
    }

    public function test_the_line_is_hidden_without_a_loan_account(): void
    {
        $this->tx('4200', '100.00');

        $this->assertNull($this->cover()['loan_balance']);
        $this->assertStringNotContainsString(self::LINE, $this->text($this->screen(), '//*[@id="weekly-cover"]'));
        $this->assertStringNotContainsString(self::LINE, implode(' ', $this->pdfPages($this->download())));
    }

    public function test_the_line_is_hidden_when_nothing_is_owed(): void
    {
        $this->loanWeek(1000.10);   // paid off by the week's Harvest money

        $this->assertNull($this->cover()['loan_balance']);
        $this->assertSame(30.05, $this->cover()['total_payments']);
        $this->assertCount(0, $this->screen()->query('//tr[@data-cover="loan_balance"]'));
    }

    public function test_the_line_is_hidden_before_the_loan_began(): void
    {
        $this->loan(500);

        $this->assertNull($this->cover(['from' => '2025-12-22', 'to' => '2025-12-28'])['loan_balance']);
    }

    public function test_the_cover_note_stays_one_page_with_every_line_and_the_longest_title(): void
    {
        $this->loan(99000000);
        $this->tx('4300', '88000000.00', cash: '1536');
        $this->tx('4200', '1000000.00');
        $this->tx('5201', '900000.00');
        $title = str_pad('', 150, 'HARVEST WEEK ');   // the longest accepted
        $user = User::factory()->create()->assignRole('Finance Officer');

        $pages = $this->pdfPages($this->actingAs($user)->get(route('finance.weekly-report.pdf', self::WEEK + ['title' => $title]))->assertOk());

        foreach (['LESS: LOAN REPAYMENTS 88,000,000.00', self::LINE . ' 11,000,000.00', 'ACCOUNTANT', 'AUDITOR'] as $words) {
            $this->assertStringContainsString($words, $pages[0]);
        }
        $this->assertStringContainsString('BANK DEPOSITS & BALANCES', $pages[1]);
    }

    public function test_opening_the_report_changes_no_data(): void
    {
        $this->loanWeek();
        $tables = ['transactions', 'journal_entries', 'journal_lines', 'accounts', 'loans', 'loan_repayments', 'loan_adjustments', 'loan_events'];
        $snapshot = fn () => array_map(fn ($t) => DB::table($t)->orderBy('id')->get()->toJson(), $tables);
        $before = $snapshot();

        $this->screen();
        $this->download();

        $this->assertSame($before, $snapshot());
    }
}
