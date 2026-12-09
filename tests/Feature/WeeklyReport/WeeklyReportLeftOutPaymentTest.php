<?php

namespace Tests\Feature\WeeklyReport;

use App\Models\Account;
use App\Models\JournalLine;
use App\Models\Loan;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Loans\LoanService;
use App\Services\OpeningBalances;
use App\Services\TransactionLedger;
use App\Services\WeeklyReport\WeeklyAnalysis;
use App\Services\WeeklyReport\WeeklyBankBalances;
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
 * A payment flagged weekly_report_excluded (PV-00253's cheque, for now) stays listed in its note but
 * is counted nowhere: not in the line, the totals, the analysis, the Bank Deposits table or the cover note.
 *
 * Made-up weeks: 5-11 and 12-18 October 2026; the funeral account opens with 1,000.00 as at 4 October.
 * Week 1: funeral dues 500 (into Cash on Hand), a 3,200 cheque from the funeral account (flagged), a 400
 * cheque from it (not flagged), and a 100 cash payment on 5201 (not flagged).
 */
class WeeklyReportLeftOutPaymentTest extends TestCase
{
    use RefreshDatabase;

    private const WEEK_1 = ['from' => '2026-10-05', 'to' => '2026-10-11'];
    private const WEEK_2 = ['from' => '2026-10-12', 'to' => '2026-10-18'];

    /** @var array<string, Account> by code */
    private array $a = [];
    private Transaction $flagged;
    private Transaction $cheque;
    private Transaction $cash;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->account('1000', 'CURRENT ASSETS', 'Asset', null, true);
        foreach (array_merge(config('weekly_report.church_accounts'), ['1100', '1533', '1535']) as $code) {
            $this->account($code, $code === '1100' ? 'Cash on Hand' : "Account {$code}", 'Asset', '1000');
        }
        foreach (['4101', '4200', '4300', '4405'] as $code) {
            $this->account($code, "Income {$code}", 'Income');
        }
        foreach (['5101', '5102', '5201'] as $code) {
            $this->account($code, "Expense {$code}", 'Expense');
        }

        $this->open(['1530' => 1000]);
        $this->tx('4405', '500.00', '2026-10-06');
        $this->flagged = $this->tx('5101', '3200.00', '2026-10-07', '1530', 'Cheque', flagged: true);
        $this->cheque = $this->tx('5101', '400.00', '2026-10-08', '1530', 'Cheque');
        $this->cash = $this->tx('5201', '100.00', '2026-10-09');
    }

    private function account(string $code, string $name, string $type, ?string $parent = null, bool $group = false): void
    {
        $this->a[$code] = Account::create([
            'code' => $code, 'name' => $name, 'type' => $type, 'parent_id' => $parent ? $this->a[$parent]->id : null,
            'is_group' => $group, 'is_active' => true, 'sort_order' => (int) $code,
        ]);
    }

    private function tx(string $code, string $amount, string $date, string $cash = '1100', string $method = 'Cash', bool $flagged = false): Transaction
    {
        $tx = Transaction::create([
            'type' => 'Other', 'category' => $this->a[$code]->type === 'Income' ? 'Income' : 'Expense', 'account_id' => $this->a[$code]->id,
            'amount' => $amount, 'transaction_date' => $date, 'payment_method' => $method, 'status' => 'Confirmed',
            'cheque_number' => $method === 'Cheque' ? '000123' : null,
        ]);
        app(TransactionLedger::class)->repost($tx, $this->a[$cash]->id);
        if ($flagged) {
            Transaction::whereKey($tx->id)->update(['weekly_report_excluded' => true]);
        }

        return $tx->fresh();
    }

    /** @param array<string, float> $amounts by account code */
    private function open(array $amounts, string $asAt = '2026-10-04'): void
    {
        $byId = [];
        foreach ($amounts as $code => $amount) {
            $byId[$this->a[$code]->id] = (int) round($amount * 100);
        }
        app(OpeningBalances::class)->save($byId, $asAt);
    }

    private function flag(Transaction $tx, bool $on): void
    {
        Transaction::whereKey($tx->id)->update(['weekly_report_excluded' => $on]);
    }

    private function report(array $week = self::WEEK_1): array
    {
        return app(WeeklyReport::class)->build($week['from'], $week['to']);
    }

    private function bank(array $week = self::WEEK_1): array
    {
        $report = $this->report($week);

        return app(WeeklyBankBalances::class)->build($report, app(WeeklyAnalysis::class)->build($report));
    }

    /** The payment line (page one / note) that holds an account's payments. */
    private function line(array $report, string $code): array
    {
        return collect($report['payments'])->first(fn (array $l) => collect($l['rows'])->contains('account_code', $code));
    }

    /** @return list<?float> b/f, deposit, withdrawal, balance */
    private function row(array $bank, string $code): array
    {
        $r = collect($bank['rows'])->firstWhere('code', $code);

        return [$r['bf'], $r['deposit'], $r['withdrawal'], $r['balance']];
    }

    private function user(string $role = 'Finance Officer'): User
    {
        return User::factory()->create()->assignRole($role);
    }

    private function screen(array $week = self::WEEK_1): DOMXPath
    {
        $html = $this->actingAs($this->user())->get(route('finance.weekly-report', $week))->assertOk()->getContent();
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

    /** The words of a PDF (dompdf writes each page as one compressed stream of UTF-16 strings). */
    private function pdfText(TestResponse $response): string
    {
        preg_match_all('~stream\r?\n(.*?)\r?\nendstream~s', $response->getContent(), $streams);

        $all = [];
        foreach ($streams[1] as $stream) {
            $content = @gzuncompress($stream);
            if ($content === false || ! preg_match('~\bBT\b.*\bET\b~s', $content)) {
                continue;
            }
            preg_match_all('~\[?\(((?:\\\\.|[^\\\\)])*)\)\]?\s*T[Jj]~s', $content, $strings);
            foreach ($strings[1] as $s) {
                $all[] = mb_convert_encoding(preg_replace_callback('~\\\\(.)~s', fn ($m) => ['n' => "\n", 'r' => "\r", 't' => "\t"][$m[1]] ?? $m[1], $s), 'UTF-8', 'UTF-16BE');
            }
        }

        return trim(preg_replace('/\s+/u', ' ', implode(' ', $all)));
    }

    // ── the report ────────────────────────────────────────────

    public function test_the_flagged_payment_is_listed_but_not_counted(): void
    {
        $report = $this->report();
        $line = $this->line($report, '5101');

        $this->assertSame(400.0, $line['amount']);                        // the 400 cheque only
        $this->assertSame(['count' => 1, 'amount' => 3200.0], $line['excluded']);
        $this->assertCount(2, $line['rows']);                              // both are listed
        $byAmount = collect($line['rows'])->keyBy('amount');
        $this->assertFalse($byAmount[3200.0]['counted']);
        $this->assertTrue($byAmount[400.0]['counted']);                   // an unflagged cheque still counts
        $this->assertTrue($this->line($report, '5201')['rows'][0]['counted']);   // so does cash
        $this->assertSame(['count' => 0, 'amount' => 0.0], $this->line($report, '5201')['excluded']);

        $this->assertSame(500.0, $report['total_payments']);               // 400 + 100
        $this->assertSame(500.0, $report['total_receipts']);
        $this->assertSame(0.0, $report['balance']);
    }

    public function test_the_analysis_the_bank_table_and_the_cover_note_leave_it_out_and_agree(): void
    {
        $report = $this->report();
        $analysis = app(WeeklyAnalysis::class)->build($report);
        $funeral = collect($analysis['sections'])->firstWhere('key', 'funeral');

        $this->assertSame([500.0, 400.0, 100.0], [$funeral['gross'], $funeral['expenditure'], $funeral['net']]);
        $this->assertSame([], $analysis['differences']);                    // the analysis still agrees with page one
        $this->assertSame(500.0, $analysis['expenditure']);

        $bank = $this->bank();
        $this->assertSame([1000.0, 100.0, 0.0, 1100.0], $this->row($bank, '1530'));   // Deposit is the section's net
        $this->assertSame($funeral['net'], $this->row($bank, '1530')[1]);
        $this->assertSame([0.0, -100.0, 0.0, -100.0], $this->row($bank, '1523'));
        $this->assertSame(0.0, $bank['totals']['deposit']);
        $this->assertSame(0.0, $bank['totals']['withdrawal']);
        $this->assertSame(1000.0, $bank['totals']['balance']);

        $cover = app(WeeklyCover::class)->build($report);
        $this->assertSame([500.0, 500.0, null, 0.0], [$cover['total_receipts'], $cover['total_payments'], $cover['loan_repayments'], $cover['balance']]);
    }

    public function test_clearing_the_flag_brings_the_old_figures_back(): void
    {
        $this->flag($this->flagged, false);

        $report = $this->report();
        $this->assertSame(3600.0, $this->line($report, '5101')['amount']);
        $this->assertSame(0, $this->line($report, '5101')['excluded']['count']);
        $this->assertSame(3700.0, $report['total_payments']);
        $this->assertSame([1000.0, -3100.0, 0.0, -2100.0], $this->row($this->bank(), '1530'));
        $this->assertSame(-3200.0, app(WeeklyCover::class)->build($report)['balance']);
    }

    public function test_a_later_weeks_bf_follows(): void
    {
        // Week 2 has nothing of its own: its b/f is week 1's balance, without the 3,200
        $this->assertSame([1100.0, 0.0, 0.0, 1100.0], $this->row($this->bank(self::WEEK_2), '1530'));

        $this->flag($this->flagged, false);
        $this->assertSame([-2100.0, 0.0, 0.0, -2100.0], $this->row($this->bank(self::WEEK_2), '1530'));
    }

    public function test_a_fully_excluded_line_stays_at_zero_with_its_note_number(): void
    {
        $only = $this->tx('5102', '250.00', '2026-10-10', '1530', 'Cheque', flagged: true);
        $notes = fn () => collect($this->report()['payments'])->mapWithKeys(fn (array $l) => [$l['rows'][0]['account_code'] => $l['note']])->all();

        $with = $notes();
        $report = $this->report();
        $line = $this->line($report, '5102');
        $this->assertSame(0.0, $line['amount']);
        $this->assertSame(['count' => 1, 'amount' => 250.0], $line['excluded']);
        $this->assertCount(1, $line['rows']);
        $this->assertSame(500.0, $report['total_payments']);               // unchanged by the extra flagged payment

        $this->flag($only, false);   // later notes keep their numbers whether or not it counts
        $this->assertSame($with, $notes());
    }

    public function test_the_books_are_untouched(): void
    {
        $this->assertSame('3200.00', $this->flagged->amount);
        $this->assertSame('Confirmed', $this->flagged->status);
        $this->assertSame(3600.0, round((float) JournalLine::where('account_id', $this->a['5101']->id)->sum('debit'), 2));
        $this->assertSame(3600.0, round((float) JournalLine::where('account_id', $this->a['1530']->id)->sum('credit'), 2));
        $this->assertNotNull(app(TransactionLedger::class)->entry($this->flagged));
    }

    // ── the page and the PDF ──────────────────────────────────

    public function test_the_screen_marks_the_row_and_says_what_the_total_leaves_out(): void
    {
        $page = $this->screen();
        $note = '//section[starts-with(@id, "note-")][contains(., "Expense 5101")]';

        $this->assertCount(1, $page->query($note . '//tr[@data-excluded]'));
        $this->assertStringContainsString('Not in totals', $this->text($page, $note . '//tr[@data-excluded]'));
        $this->assertCount(1, $page->query($note . '//tr[@data-entry][not(@data-excluded)]'));
        $this->assertSame('TOTAL (excludes 1 entry of 3,200.00) 400.00', $this->text($page, $note . '//tfoot//tr'));

        // Every other note keeps its plain TOTAL
        $this->assertSame('TOTAL 100.00', $this->text($page, '//section[starts-with(@id, "note-")][contains(., "General Expenses")]//tfoot//tr'));
        $this->assertCount(0, $page->query('//section[starts-with(@id, "note-")][not(contains(., "Expense 5101"))]//*[@data-not-in-totals]'));

        // Page one and the cover note count the line without it
        $this->assertStringContainsString('400.00', $this->text($page, '//*[@id="weekly-returns"]//tr[contains(., "Expense 5101")]'));
        $this->assertSame('500.00', $this->text($page, '//*[@id="weekly-returns"]//tr[td[1][normalize-space()="TOTAL PAYMENTS"]]/td[last()]'));
        $this->assertSame('500.00', $this->text($page, '//*[@data-cover="total_payments"]/td[last()]'));
        $this->assertSame('0.00', $this->text($page, '//*[@data-cover="balance"]/td[last()]'));
    }

    public function test_the_pdf_marks_the_row_and_the_total_too(): void
    {
        $text = $this->pdfText($this->actingAs($this->user())->get(route('finance.weekly-report.pdf', self::WEEK_1))->assertOk());

        $this->assertStringContainsString('Not in totals', $text);
        $this->assertStringContainsString('TOTAL (excludes 1 entry of 3,200.00)', $text);
    }

    public function test_a_week_with_nothing_flagged_looks_as_before(): void
    {
        $page = $this->screen(self::WEEK_2);

        $this->assertCount(0, $page->query('//*[@data-excluded]'));
        $this->assertCount(0, $page->query('//*[@data-not-in-totals]'));
        $this->assertStringNotContainsString('excludes', $this->text($page, '//*[@id="weekly-notes"]'));
    }

    // ── loan repayments are never left out ────────────────────

    public function test_loan_repayments_are_never_left_out(): void
    {
        $this->account('2000', 'LIABILITIES', 'Liability', null, true);
        $this->account('2100', 'Loan from the credit union', 'Liability', '2000');
        $this->account('3000', 'EQUITY', 'Equity', null, true);
        $service = app(LoanService::class);
        $service->create([
            'lender' => 'CU', 'liability_account_id' => $this->a['2100']->id, 'opening_balance' => 400, 'opening_date' => '2026-01-01',
            'opening_counter_account_id' => $service->openingEquityAccount()->id, 'repayment_start_date' => '2026-01-01',
            'counted_types' => ['Harvest'], 'repayment_source' => Loan::SOURCE_RECEIVED,
        ], User::factory()->create()->id);

        $harvest = Transaction::create([
            'type' => 'Harvest', 'category' => 'Income', 'account_id' => $this->a['4300']->id, 'amount' => '1000.00',
            'transaction_date' => '2026-10-07', 'payment_method' => 'Cash', 'status' => 'Confirmed',
        ]);
        app(TransactionLedger::class)->repost($harvest, $this->a['1536']->id);

        $before = $this->report();
        $repaid = WeeklyReport::loanRepayments($before);
        $this->assertCount(1, $repaid);
        $this->assertSame(400.0, app(WeeklyCover::class)->build($before)['loan_repayments']);
        $withdrawn = $this->row($this->bank(), '1536')[2];
        $this->assertSame(400.0, $withdrawn);

        // Flag the Harvest money itself: the repayment, its row and the withdrawal do not move
        $this->flag($harvest, true);
        $after = $this->report();
        $this->assertTrue(WeeklyReport::loanRepayments($after)->every(fn (array $row) => $row['counted']));
        $this->assertSame(400.0, app(WeeklyCover::class)->build($after)['loan_repayments']);
        $this->assertSame($withdrawn, $this->row($this->bank(), '1536')[2]);
        $this->assertSame($before['total_receipts'], $after['total_receipts']);
    }

    // ── the migration ─────────────────────────────────────────

    private function migrate(): void
    {
        (require base_path('database/migrations/2026_12_10_100000_add_weekly_report_excluded_to_transactions.php'))->up();
    }

    private function flags(): array
    {
        return DB::table('transactions')->orderBy('id')->pluck('weekly_report_excluded', 'id')->map(fn ($v) => (bool) $v)->all();
    }

    public function test_the_migration_flags_txn_01534_only_and_is_safe_to_run_twice(): void
    {
        DB::table('transactions')->update(['weekly_report_excluded' => false]);
        DB::table('transactions')->where('id', $this->flagged->id)->update(['reference' => 'TXN-01534']);

        $this->migrate();
        $expected = DB::table('transactions')->pluck('id')->mapWithKeys(fn ($id) => [$id => $id === $this->flagged->id])->all();
        $this->assertSame($expected, $this->flags());

        $this->migrate();   // again: nothing more changes
        $this->assertSame($expected, $this->flags());
    }

    public function test_the_migration_is_quiet_when_the_reference_does_not_exist(): void
    {
        DB::table('transactions')->update(['weekly_report_excluded' => false]);
        $this->assertSame(0, DB::table('transactions')->where('reference', 'TXN-01534')->count());

        $this->migrate();

        $this->assertNotContains(true, $this->flags());
    }
}
