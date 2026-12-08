<?php

namespace Tests\Feature\WeeklyReport;

use App\Models\Account;
use App\Models\Loan;
use App\Models\LoanRepayment;
use App\Models\Transaction;
use App\Models\User;
use App\Services\LedgerService;
use App\Services\Loans\LoanService;
use App\Services\OpeningBalances;
use App\Services\TransactionLedger;
use App\Services\WeeklyReport\WeeklyAnalysis;
use App\Services\WeeklyReport\WeeklyBankBalances;
use App\Services\WeeklyReport\WeeklyReport;
use Database\Seeders\RolesAndPermissionsSeeder;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Bank Deposits & Balances. Made-up weeks: 5-11 and 12-18 October 2026, opening balances as
 * at 4 October. Money is received into and paid from Cash on Hand unless a test says otherwise.
 */
class WeeklyReportBankPageTest extends TestCase
{
    use RefreshDatabase;

    private const WEEK_1 = ['from' => '2026-10-05', 'to' => '2026-10-11'];
    private const WEEK_2 = ['from' => '2026-10-12', 'to' => '2026-10-18'];

    /** @var array<string, Account> by code */
    private array $a = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->account('1000', 'CURRENT ASSETS', 'Asset', null, true);
        foreach (array_merge(config('weekly_report.church_accounts'), ['1100', '1533', '1535']) as $code) {
            $this->account($code, $code === '1100' ? 'Cash on Hand' : "Account {$code}", 'Asset', '1000');
        }
        foreach (['4101', '4200', '4405', '4407', '4500'] as $code) {
            $this->account($code, "Income {$code}", 'Income');
        }
        foreach (['5201', '5315'] as $code) {
            $this->account($code, "Expense {$code}", 'Expense');
        }
    }

    private function account(string $code, string $name, string $type, ?string $parent = null, bool $group = false): void
    {
        $this->a[$code] = Account::create([
            'code' => $code, 'name' => $name, 'type' => $type, 'parent_id' => $parent ? $this->a[$parent]->id : null,
            'is_group' => $group, 'is_active' => true, 'sort_order' => (int) $code,
        ]);
    }

    private function tx(string $code, string $amount, string $date = '2026-10-07', string $cash = '1100'): void
    {
        $category = $this->a[$code]->type === 'Income' ? 'Income' : 'Expense';
        $tx = Transaction::create([
            'type' => 'Other', 'category' => $category, 'account_id' => $this->a[$code]->id, 'amount' => $amount,
            'transaction_date' => $date, 'payment_method' => 'Cash', 'status' => 'Confirmed',
        ]);
        app(TransactionLedger::class)->repost($tx, $this->a[$cash]->id);
    }

    /** @param list<array{string, float|int, float|int}> $lines [account, debit, credit] */
    private function journal(array $lines, string $date = '2026-10-08', string $source = 'manual'): void
    {
        app(LedgerService::class)->postEntry(
            array_map(fn (array $l) => ['account_id' => $this->a[$l[0]]->id, 'debit' => $l[1], 'credit' => $l[2]], $lines),
            $date, 'Movement', $source,
        );
    }

    private function transfer(string $from, string $to, float $amount, string $date = '2026-10-08'): void
    {
        $this->journal([[$to, $amount, 0], [$from, 0, $amount]], $date, 'bank_transfer');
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

    private function bank(array $week = self::WEEK_1): array
    {
        $report = app(WeeklyReport::class)->build($week['from'], $week['to']);

        return app(WeeklyBankBalances::class)->build($report, app(WeeklyAnalysis::class)->build($report));
    }

    /** @return array<string, list<?float>> code => [b/f, deposit, withdrawal, balance] */
    private function rows(array $bank, ?array $only = null): array
    {
        $rows = [];
        foreach ($bank['rows'] as $r) {
            if (! $only || in_array($r['code'], $only, true)) {
                $rows[$r['code']] = [$r['bf'], $r['deposit'], $r['withdrawal'], $r['balance']];
            }
        }

        return $rows;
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

    private function download(array $week = self::WEEK_1): TestResponse
    {
        return $this->actingAs($this->user())->get(route('finance.weekly-report.pdf', $week))->assertOk();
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

    /** A week with income, spending and transfers of every kind. */
    private function sampleWeek(): void
    {
        $this->open(['1523' => 1000, '1522' => 200, '1536' => 5000, '1527' => 10.5, '1534' => 70, '1100' => 999]);

        $this->tx('4200', '9055.00');                      // 7,244.00 to A/C 51, 1,811.00 to Tithe on Tithe
        $this->tx('4101', '900.00');
        $this->tx('5201', '300.00');                       // general expense from cash: charged to A/C 51
        $this->tx('5201', '44.00', cash: '1523');          // paid from A/C 51: also in its net, not a withdrawal
        $this->tx('4500', '5080.00');
        $this->tx('5315', '250.00');                       // more than Auxiliary receives
        $this->tx('4407', '100.00');
        $this->transfer('1100', '1523', 7000);             // banking: ignored
        $this->transfer('1523', '1522', 1500);             // between two of the accounts
        $this->transfer('1536', '1100', 600);              // cash taken out
        $this->transfer('1536', '1533', 25);               // to an account not on the page
        $this->transfer('1100', '1522', 33);               // banking: ignored
    }

    public function test_the_sample_week(): void
    {
        $this->sampleWeek();

        $bank = $this->bank();

        $this->assertSame([
            // code        b/f     deposit  withdrawal  balance
            '1523' => [1000.0, 7800.0, 1500.0, 7300.0],     // 7244 + 900 - 344
            '1524' => [0.0, 0.0, 0.0, 0.0],
            '1522' => [200.0, 1500.0, 0.0, 1700.0],         // only the transfer from A/C 51
            '1536' => [5000.0, 5080.0, 625.0, 9455.0],
            '1528' => [0.0, 0.0, 0.0, 0.0],
            '1532' => [0.0, 0.0, 0.0, 0.0],
            '1530' => [0.0, 0.0, 0.0, 0.0],
            '1531' => [0.0, 0.0, 0.0, 0.0],
            '1527' => [10.5, 1811.0, 0.0, 1821.5],
            '1526' => [0.0, 0.0, 0.0, 0.0],
            '1534' => [70.0, -150.0, 0.0, -80.0],           // a negative deposit shows as it is
        ], array_combine(array_column($bank['rows'], 'code'), array_values($this->rows($bank))));
        $this->assertSame(['bf' => 6280.5, 'deposit' => 16041.0, 'withdrawal' => 2125.0, 'balance' => 20196.5], $bank['totals']);
        $this->assertSame([['from' => 'ATWIMA RURAL BANK A/C 51', 'amount' => 1500.0]], $bank['rows'][2]['received']);
    }

    public function test_deposits_agree_with_the_analysis_net_except_for_transfers_received(): void
    {
        $this->sampleWeek();
        $report = app(WeeklyReport::class)->build(self::WEEK_1['from'], self::WEEK_1['to']);
        $nets = collect(app(WeeklyAnalysis::class)->build($report)['sections'])->mapWithKeys(fn ($s, $i) => [config("weekly_report.analysis.sections.{$i}.accounts.0") => $s['net']]);

        foreach ($this->bank()['rows'] as $row) {
            $received = array_sum(array_column($row['received'], 'amount'));
            $this->assertSame((float) $nets[$row['code']], round($row['deposit'] - $received, 2), $row['code']);
        }
    }

    public function test_payments_are_not_counted_again_as_withdrawals(): void
    {
        $this->open(['1523' => 100]);
        $this->tx('5201', '30.00', cash: '1523');

        $this->assertSame(['1523' => [100.0, -30.0, 0.0, 70.0]], $this->rows($this->bank(), ['1523']));
    }

    public function test_the_funeral_accounts_count_as_one(): void
    {
        $this->open(['1530' => 100, '1535' => 25]);
        $this->tx('4405', '10.00');
        $this->transfer('1530', '1535', 40);   // between the two: no movement
        $this->transfer('1535', '1100', 5);

        $this->assertSame(['1530' => [125.0, 10.0, 5.0, 130.0]], $this->rows($this->bank(), ['1530']));
    }

    public function test_a_journal_that_pays_and_transfers_at_once_splits_the_money(): void
    {
        $this->open(['1523' => 1000]);
        $this->journal([['5201', 5, 0], ['1524', 95, 0], ['1523', 0, 100]]);

        $this->assertSame(['1523' => [1000.0, -5.0, 95.0, 900.0], '1524' => [0.0, 95.0, 0.0, 95.0]], $this->rows($this->bank(), ['1523', '1524']));
    }

    public function test_nothing_dated_on_or_before_the_as_at_date_is_added(): void
    {
        $this->tx('4200', '5000.00', '2026-09-01');
        $this->tx('4101', '70.00', '2026-10-04');                // on the As at date itself
        $this->transfer('1523', '1100', 400, '2026-10-01');
        $this->open(['1523' => 1000]);
        $this->tx('4101', '8.00', '2026-10-05');

        $this->assertSame(['1523' => [1000.0, 8.0, 0.0, 1008.0]], $this->rows($this->bank(), ['1523']));
    }

    public function test_the_balance_brought_forward_is_last_weeks_balance(): void
    {
        $this->sampleWeek();
        $this->tx('4101', '12.00', '2026-10-12');
        $this->transfer('1536', '1527', 100, '2026-10-14');

        $first = $this->bank(self::WEEK_1);
        $second = $this->bank(self::WEEK_2);

        $this->assertSame(array_column($first['rows'], 'balance'), array_column($second['rows'], 'bf'));
        $this->assertSame($first['totals']['balance'], $second['totals']['bf']);
        $this->assertSame(['1536' => [9455.0, 0.0, 100.0, 9355.0], '1527' => [1821.5, 100.0, 0.0, 1921.5]],
            array_replace(['1536' => null, '1527' => null], $this->rows($second, ['1536', '1527'])));
    }

    public function test_the_movements_after_the_as_at_date_and_before_the_week_are_included(): void
    {
        $this->open(['1523' => 1000], '2026-09-30');             // a Wednesday
        $this->tx('4101', '10.00', '2026-10-01');
        $this->tx('4101', '20.00', '2026-10-04');
        $this->transfer('1523', '1100', 5, '2026-10-02');

        $this->assertSame(['1523' => [1025.0, 0.0, 0.0, 1025.0]], $this->rows($this->bank(), ['1523']));
    }

    public function test_the_tithe_is_split_week_by_week_so_weeks_chain_to_the_pesewa(): void
    {
        $this->open(['1523' => 0.01]);
        // Each week's 20% of 0.03 rounds up to 0.01; taken together, 0.06 would give 0.01 only.
        $this->tx('4200', '0.03', '2026-10-06');
        $this->tx('4200', '0.03', '2026-10-13');

        $third = $this->bank(['from' => '2026-10-19', 'to' => '2026-10-25']);
        $second = $this->bank(self::WEEK_2);

        $this->assertSame(array_column($second['rows'], 'balance'), array_column($third['rows'], 'bf'));
        $this->assertSame(['1523' => [0.05, 0.0, 0.0, 0.05], '1527' => [0.02, 0.0, 0.0, 0.02]], $this->rows($third, ['1523', '1527']));
    }

    public function test_accounts_without_an_opening_balance_start_at_zero_and_are_listed(): void
    {
        $this->open(['1523' => 100, '1522' => 5]);
        $this->tx('4500', '40.00');

        $bank = $this->bank();

        $this->assertSame(['1536' => [0.0, 40.0, 0.0, 40.0]], $this->rows($bank, ['1536']));
        $this->assertCount(9, $bank['assumed_zero']);
        $this->assertNotContains('ATWIMA RURAL BANK A/C 51', $bank['assumed_zero']);

        $page = $this->screen();
        $warning = $this->text($page, '//*[@data-opening-warning]');
        $this->assertStringContainsString('No opening balance is saved for these accounts, so 0.00 is used', $warning);
        $this->assertStringContainsString('C/U - HARVEST & PROJECT A/C', $warning);
        $this->assertStringNotContainsString('FIDELITY BANK', $warning);
        $this->assertStringNotContainsString('No opening balance is saved', implode(' ', $this->pdfPages($this->download())));
    }

    public function test_no_warning_when_every_account_has_one(): void
    {
        $this->open(array_fill_keys(config('weekly_report.church_accounts'), 1.0));

        $this->assertCount(0, $this->screen()->query('//*[@data-opening-warning]'));
    }

    public function test_with_no_opening_balance_saved_the_balances_are_dashes(): void
    {
        $this->tx('4101', '8.00');
        $this->open(['1100' => 500]);   // cash on hand is not on this page

        $bank = $this->bank();

        $this->assertSame(['1523' => [null, 8.0, 0.0, null]], $this->rows($bank, ['1523']));
        $this->assertSame(['bf' => null, 'deposit' => 8.0, 'withdrawal' => 0.0, 'balance' => null], $bank['totals']);
        $this->assertSame([], $bank['assumed_zero']);

        $page = $this->screen();
        $this->assertSame('ATWIMA RURAL BANK A/C 51 — 8.00 0.00 —', $this->text($page, '//*[@id="weekly-bank"]//tr[@data-account="1523"]'));
        $this->assertSame('TOTAL DEPOSITS & BALANCES — 8.00 0.00 —', $this->text($page, '//*[@id="weekly-bank"]//tr[@data-total]'));
        $this->assertStringContainsString('ATWIMA RURAL BANK A/C 51 — 8.00 0.00 —', $this->pdfPages($this->download())[1]);
    }

    public function test_a_week_starting_on_or_before_the_as_at_date_shows_dashes(): void
    {
        $this->open(['1523' => 100], '2026-10-05');   // the first day of week 1

        foreach ([self::WEEK_1, ['from' => '2026-09-28', 'to' => '2026-10-04']] as $week) {
            $bank = $this->bank($week);
            $this->assertSame([null, null], [$bank['totals']['bf'], $bank['totals']['balance']]);
            $this->assertSame([null], array_values(array_unique(array_column($bank['rows'], 'bf'))));
            $this->assertSame([], $bank['assumed_zero']);
        }
        $this->assertSame(100.0, $this->bank(['from' => '2026-10-06', 'to' => '2026-10-11'])['rows'][0]['bf']);
    }

    public function test_the_screen_shows_the_columns_total_footnote_note_and_signatures(): void
    {
        $this->sampleWeek();

        $page = $this->screen();

        $text = $this->text($page, '//*[@id="weekly-bank"]');
        $this->assertStringStartsWith(
            'ASSEMBLIES OF GOD, GHANA RHEMA ASSEMBLY, ATONSU CENTRAL BANK DEPOSITS & BALANCES For the week ending 11th October, 2026 '
            . 'BANKS (GHS) BAL B/F DEPOSIT WITHDRAWAL BALANCE ATWIMA RURAL BANK A/C 51 1,000.00 7,800.00 1,500.00 7,300.00',
            $text,
        );
        $this->assertStringContainsString('FIDELITY BANK 200.00 1,500.00 * 0.00 1,700.00', $text);
        $this->assertStringContainsString('C/U - AUXILIARY DEPARTMENTS 70.00 -150.00 0.00 -80.00 TOTAL DEPOSITS & BALANCES 6,280.50 16,041.00 2,125.00 20,196.50', $text);
        $this->assertStringContainsString('* FIDELITY BANK: the deposit includes GHS 1,500.00 transferred from ATWIMA RURAL BANK A/C 51.', $text);
        $this->assertStringContainsString('PREPARED BY: ACCOUNTANT CHECKED BY: TREASURER VERIFIED BY: FINANCE MANAGER AUTHENTICATE BY: AUDITOR', $text);
        $this->assertStringEndsWith("Balance is what each account should hold if every week's net is banked. It may differ from the bank statement.", $text);
        $this->assertCount(11, $page->query('//*[@id="weekly-bank"]//tr[@data-account]'));
        $this->assertCount(4, $page->query('//*[@id="weekly-bank"]//*[@data-signatures]//div[contains(@style, "dotted")]'));
    }

    public function test_the_page_order_on_screen_with_the_warnings_first(): void
    {
        $this->open(['1523' => 100]);
        $this->tx('4101', '5.00', cash: '1533');   // a check

        $page = $this->screen();

        $order = array_map(fn ($n) => $n->getAttribute('id') ?: ($n->hasAttribute('data-opening-warning') ? 'opening' : $n->getAttribute('data-check')),
            iterator_to_array($page->query('//*[@id="weekly-cover" or @id="weekly-bank" or @id="weekly-analysis" or @id="weekly-returns" or @id="weekly-notes" or @data-opening-warning or @data-check]')));

        $this->assertSame(['opening', 'outside_accounts', 'weekly-cover', 'weekly-bank', 'weekly-analysis', 'weekly-returns', 'weekly-notes'], $order);
    }

    public function test_the_page_order_and_numbering_in_the_pdf(): void
    {
        $this->sampleWeek();

        $response = $this->download();
        $pages = $this->pdfPages($response);
        $count = preg_match_all('~/Type\s*/Page\b(?!s)~', $response->getContent());

        $this->assertCount($count, $pages);
        foreach ($pages as $i => $page) {
            $this->assertStringContainsString('Page ' . ($i + 1) . " of {$count}", $page);
        }
        $first = fn (string $words) => array_key_first(array_filter($pages, fn (string $p) => str_contains($p, $words)));
        $this->assertSame([0, 1, 2], [$first('WEEKLY FINANCIAL REPORT'), $first('BANK DEPOSITS & BALANCES'), $first('OCTOBER 2026 ANALYSIS')]);
        $this->assertLessThan($first('NOTES TO WEEKLY RETURNS'), $first('STATEMENT OF WEEKLY RECEIPTS AND PAYMENTS'));
        $this->assertLessThan($first('STATEMENT OF WEEKLY RECEIPTS AND PAYMENTS'), $first('OCTOBER 2026 ANALYSIS'));

        $bank = $pages[1];
        $this->assertStringContainsString('TOTAL DEPOSITS & BALANCES 6,280.50 16,041.00 2,125.00 20,196.50', $bank);
        $this->assertStringContainsString('transferred from ATWIMA RURAL BANK A/C 51.', $bank);
        $this->assertStringContainsString('AUTHENTICATE BY: AUDITOR', $bank);
        $this->assertStringNotContainsString('should hold', implode(' ', $pages));   // the screen note
        $this->assertStringNotContainsString('OCTOBER 2026 ANALYSIS', $bank);       // it has its own page
    }

    // ── loan repayments ───────────────────────────────────────

    private const FOOTNOTE = 'Withdrawal includes loan repayment taken by the credit union.';

    /** A credit union loan that takes Harvest money, by default from the account it was paid into. */
    private function loan(float $owed, array $more = []): Loan
    {
        $this->account('2000', 'LIABILITIES', 'Liability', null, true);
        $this->account('2100', 'Loan from the credit union', 'Liability', '2000');
        $this->account('3000', 'EQUITY', 'Equity', null, true);
        $this->account('4300', 'Income 4300', 'Income');
        $service = app(LoanService::class);

        return $service->create($more + [
            'lender' => 'CU', 'liability_account_id' => $this->a['2100']->id, 'opening_balance' => $owed, 'opening_date' => '2026-01-01',
            'opening_counter_account_id' => $service->openingEquityAccount()->id, 'repayment_start_date' => '2026-01-01',
            'counted_types' => ['Harvest'], 'repayment_source' => Loan::SOURCE_RECEIVED,
        ], User::factory()->create()->id);
    }

    private function harvest(string $amount, string $date = '2026-10-07', ?string $cash = '1536'): void
    {
        $tx = Transaction::create([
            'type' => 'Harvest', 'category' => 'Income', 'account_id' => $this->a['4300']->id, 'amount' => $amount,
            'transaction_date' => $date, 'payment_method' => 'Cash', 'status' => 'Confirmed',
        ]);
        if ($cash) {
            app(TransactionLedger::class)->repost($tx, $this->a[$cash]->id);
        }
    }

    /** Harvest 1,000 into the Harvest account, 400 of it taken for the loan, with tithe and spending beside it. */
    private function loanWeek(): void
    {
        $this->loan(400);
        $this->open(['1523' => 100, '1536' => 5]);
        $this->harvest('1000.00');
        $this->tx('4200', '100.00');
        $this->tx('5201', '30.00', cash: '1523');
    }

    public function test_a_repayment_of_all_the_harvest_money_shows_as_deposit_and_withdrawal(): void
    {
        $this->loan(5000);
        $this->open(['1523' => 100]);   // so the Harvest account starts at 0.00
        $this->harvest('1000.00');

        $bank = $this->bank();

        $this->assertSame(['1536' => [0.0, 1000.0, 1000.0, 0.0]], $this->rows($bank, ['1536']));
        $this->assertSame(['bf' => 100.0, 'deposit' => 1000.0, 'withdrawal' => 1000.0, 'balance' => 100.0], $bank['totals']);
        $this->assertTrue($bank['loan_withdrawals']);
    }

    public function test_a_repayment_smaller_than_the_receipts_beside_spending_and_transfers(): void
    {
        $this->loanWeek();
        $this->transfer('1536', '1522', 50);

        $bank = $this->bank();

        $this->assertSame([
            // code        b/f    deposit  withdrawal  balance
            '1523' => [100.0, 50.0, 0.0, 150.0],        // 80 of tithe less 30 paid from it: still netted
            '1522' => [0.0, 50.0, 0.0, 50.0],
            '1536' => [5.0, 1000.0, 450.0, 555.0],      // the repayment and the transfer
            '1527' => [0.0, 20.0, 0.0, 20.0],
        ], array_replace(array_flip(['1523', '1522', '1536', '1527']), $this->rows($bank, ['1523', '1522', '1536', '1527'])));
        $this->assertSame(['bf' => 105.0, 'deposit' => 1120.0, 'withdrawal' => 450.0, 'balance' => 775.0], $bank['totals']);
        $received = array_column($bank['rows'], 'received', 'code');
        $this->assertSame([['from' => 'C/U - HARVEST & PROJECT A/C', 'amount' => 50.0]], $received['1522']);
        $this->assertSame([], $received['1536']);
    }

    public function test_a_repayment_with_no_money_received_is_a_withdrawal_and_a_negative_balance(): void
    {
        $this->loan(5000, ['repayment_source' => Loan::SOURCE_FIXED, 'repayment_account_id' => $this->a['1536']->id]);
        $this->open(['1523' => 100]);   // so the Harvest account starts at 0.00
        $this->harvest('250.00', cash: null);   // counted by the loan, but the money is not in the ledger

        $this->assertSame(1, LoanRepayment::count());
        $bank = $this->bank();

        $this->assertSame(['1536' => [0.0, 0.0, 250.0, -250.0]], $this->rows($bank, ['1536']));
        $this->assertSame(['bf' => 100.0, 'deposit' => 0.0, 'withdrawal' => 250.0, 'balance' => -150.0], $bank['totals']);
        $this->assertTrue($bank['loan_withdrawals']);
    }

    public function test_weeks_with_repayments_chain_to_the_pesewa(): void
    {
        $this->loan(1500.02);
        $this->open(['1536' => 10.07], '2026-09-30');
        $this->harvest('100.01', '2026-10-02');    // before week 1: part of its balance brought forward
        $this->harvest('1000.03', '2026-10-07');
        $this->harvest('600.05', '2026-10-14');    // only 399.98 of the loan is left

        $first = $this->bank(self::WEEK_1);
        $second = $this->bank(self::WEEK_2);
        $third = $this->bank(['from' => '2026-10-19', 'to' => '2026-10-25']);

        $this->assertSame(['1536' => [10.07, 1000.03, 1000.03, 10.07]], $this->rows($first, ['1536']));
        $this->assertSame(['1536' => [10.07, 600.05, 399.98, 210.14]], $this->rows($second, ['1536']));
        $this->assertSame(['1536' => [210.14, 0.0, 0.0, 210.14]], $this->rows($third, ['1536']));
        foreach ([[$first, $second], [$second, $third]] as [$before, $after]) {
            $this->assertSame(array_column($before['rows'], 'balance'), array_column($after['rows'], 'bf'));
            $this->assertSame($before['totals']['balance'], $after['totals']['bf']);
        }
        $this->assertFalse($third['loan_withdrawals']);   // earlier repayments are not this week's
    }

    public function test_a_repayment_from_cash_on_hand_touches_no_account_on_the_page(): void
    {
        $this->loan(400);
        $this->open(['1523' => 100]);   // so the Harvest account starts at 0.00
        $this->harvest('1000.00', cash: '1100');

        $bank = $this->bank();

        $this->assertSame(['1536' => [0.0, 1000.0, 0.0, 1000.0]], $this->rows($bank, ['1536']));
        $this->assertSame(0.0, $bank['totals']['withdrawal']);
        $this->assertFalse($bank['loan_withdrawals']);
    }

    /** The bank page's rule moved nothing elsewhere; the Cover Note only shows the repayment on its own line. */
    public function test_the_other_pages_still_count_the_repayment_as_a_payment(): void
    {
        $this->loanWeek();

        $report = app(WeeklyReport::class)->build(self::WEEK_1['from'], self::WEEK_1['to']);
        $analysis = app(WeeklyAnalysis::class)->build($report);
        $untouched = [$report, $analysis];
        app(WeeklyBankBalances::class)->build($report, $analysis);

        $this->assertSame($untouched, [$report, $analysis]);
        $this->assertSame([1100.0, 430.0, 670.0], [$report['total_receipts'], $report['total_payments'], $report['balance']]);
        $this->assertSame(['General Expenses' => 30.0, 'Loan from the credit union' => 400.0], array_column($report['payments'], 'amount', 'label'));
        $harvest = array_column($analysis['sections'], null, 'key')['harvest'];
        $this->assertSame([1000.0, 400.0, 600.0], [$harvest['gross'], $harvest['expenditure'], $harvest['net']]);
        $this->assertSame([1100.0, 430.0, 670.0], [$analysis['gross'], $analysis['expenditure'], $analysis['net']]);
        $this->assertSame([], $analysis['differences']);

        $page = $this->screen();
        $cover = $this->text($page, '//*[@id="weekly-cover"]');
        foreach (['1,100.00', '30.00', '400.00', '670.00'] as $figure) {   // the repayment on its own line
            $this->assertStringContainsString($figure, $cover);
        }
        $this->assertStringContainsString('Loan from the credit union', $this->text($page, '//*[@id="weekly-returns"]'));
        $this->assertStringContainsString('Loan repayment', $this->text($page, '//*[@id="weekly-notes"]'));
        foreach (['weekly-cover', 'weekly-analysis', 'weekly-returns', 'weekly-notes'] as $other) {
            $this->assertStringNotContainsString(self::FOOTNOTE, $this->text($page, "//*[@id=\"{$other}\"]"));
        }
    }

    public function test_the_screen_and_pdf_show_the_repayment_and_its_footnote(): void
    {
        $this->loanWeek();

        $screen = $this->text($this->screen(), '//*[@id="weekly-bank"]');
        $pages = $this->pdfPages($this->download());

        foreach ([$screen, $pages[1]] as $shown) {
            $this->assertStringContainsString('C/U - HARVEST & PROJECT A/C 5.00 1,000.00 400.00 605.00', $shown);
            $this->assertStringContainsString('TOTAL DEPOSITS & BALANCES 105.00 1,070.00 400.00 775.00', $shown);
            $this->assertSame(1, substr_count($shown, self::FOOTNOTE));
        }
        $this->assertStringContainsString('AUTHENTICATE BY: AUDITOR', $pages[1]);   // still one page
        $this->assertSame(1, substr_count(implode(' ', $pages), self::FOOTNOTE));
    }

    public function test_there_is_no_loan_footnote_without_a_repayment(): void
    {
        $this->sampleWeek();

        $this->assertFalse($this->bank()['loan_withdrawals']);
        $this->assertStringNotContainsString(self::FOOTNOTE, $this->text($this->screen(), '//*[@id="weekly-bank"]'));
        $this->assertStringNotContainsString(self::FOOTNOTE, implode(' ', $this->pdfPages($this->download())));
    }

    public function test_opening_a_page_with_a_repayment_changes_no_data(): void
    {
        $this->loanWeek();
        $this->harvest('20.00', '2026-10-14');
        $tables = ['transactions', 'journal_entries', 'journal_lines', 'accounts', 'loans', 'loan_repayments', 'loan_events'];
        $snapshot = fn () => array_map(fn ($t) => DB::table($t)->orderBy('id')->get()->toJson(), $tables);
        $before = $snapshot();

        $this->screen(self::WEEK_2);
        $this->download(self::WEEK_2);

        $this->assertSame($before, $snapshot());
    }

    public function test_it_changes_no_data(): void
    {
        $this->sampleWeek();
        $tables = ['transactions', 'journal_entries', 'journal_lines', 'accounts'];
        $before = array_map(fn ($t) => DB::table($t)->orderBy('id')->get()->toJson(), $tables);

        $this->screen(self::WEEK_2);
        $this->download(self::WEEK_2);

        $this->assertSame($before, array_map(fn ($t) => DB::table($t)->orderBy('id')->get()->toJson(), $tables));
    }

    public function test_the_page_names_every_church_account(): void
    {
        $this->assertEqualsCanonicalizing(config('weekly_report.church_accounts'), array_map('strval', array_keys(config('weekly_report.bank_page.names'))));
        $this->assertEqualsCanonicalizing(config('weekly_report.church_accounts'), array_map(fn ($s) => $s['accounts'][0], config('weekly_report.analysis.sections')));
    }
}
