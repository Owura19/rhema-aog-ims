<?php

namespace Tests\Feature\WeeklyReport;

use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;
use App\Services\LedgerService;
use App\Services\TransactionLedger;
use App\Services\WeeklyReport\WeeklyAnalysis;
use App\Services\WeeklyReport\WeeklyReport;
use Database\Seeders\RolesAndPermissionsSeeder;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The weekly analysis page, from made-up transactions. Money is received into and paid from
 * Cash on Hand unless a test says otherwise, as the church records it.
 */
class WeeklyAnalysisTest extends TestCase
{
    use RefreshDatabase;

    private const JUNE_21 = ['from' => '2026-06-15', 'to' => '2026-06-21'];
    private const JUNE_7 = ['from' => '2026-06-01', 'to' => '2026-06-07'];

    /** Every section after A/C 51 and its empty figures, in the workbook's order. */
    private const EMPTY = 'GROSS INCOME 0.00 LESS EXPENDITURE 0.00 NET INCOME 0.00';

    /** @var array<string, Account> by code */
    private array $a = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->account('1000', 'CURRENT ASSETS', 'Asset', null, true);
        foreach (array_merge(config('weekly_report.church_accounts'), ['1100', '1535']) as $code) {
            $this->account($code, $code === '1100' ? 'Cash on Hand' : "Account {$code}", 'Asset', '1000');
        }
        $income = ['4101', '4102', '4103', '4104', '4105', '4200', '4300', '4500', '4401', '4402', '4403', '4404', '4405', '4406', '4407', '4408',
            '4409', '4410', '4411', '4412', '4413', '4414', '4700', '4702', '4703', '4704', '4706', '4707', '4708', '4709', '4710', '4711'];
        foreach ($income as $code) {
            $this->account($code, "Income {$code}", 'Income');
        }
        $this->account('4712', 'Seed Sowing', 'Income');
        foreach (['5101', '5102', '5103', '5104', '5105', '5106', '5201', '5202', '5203', '5204', '5205', '5301', '5302', '5303', '5304', '5305', '5306',
            '5307', '5308', '5309', '5310', '5311', '5312', '5313', '5314', '5315', '5999'] as $code) {
            $this->account($code, "Expense {$code}", 'Expense');
        }
        $this->account('5316', 'Bank Charges', 'Expense');
        $this->account('1410', 'Computers', 'Asset');
        $this->account('2100', 'A liability', 'Liability');
    }

    private function account(string $code, string $name, string $type, ?string $parent = null, bool $group = false): void
    {
        $this->a[$code] = Account::create([
            'code' => $code, 'name' => $name, 'type' => $type, 'parent_id' => $parent ? $this->a[$parent]->id : null,
            'is_group' => $group, 'is_active' => true, 'sort_order' => (int) $code,
        ]);
    }

    private function tx(string $code, string $amount, string $date = '2026-06-21', string $cash = '1100', array $more = []): Transaction
    {
        $category = $this->a[$code]->type === 'Income' ? 'Income' : 'Expense';
        $tx = Transaction::create($more + [
            'type' => $category === 'Expense' ? 'Expense' : 'Other', 'category' => $category, 'account_id' => $this->a[$code]->id,
            'amount' => $amount, 'transaction_date' => $date, 'payment_method' => 'Cash', 'status' => 'Confirmed',
        ]);
        app(TransactionLedger::class)->repost($tx, $this->a[$cash]->id);

        return $tx;
    }

    private function transfer(string $from, string $to, string $amount, string $date = '2026-06-20', string $source = 'bank_transfer'): void
    {
        $this->journal([[$to, (float) $amount, 0], [$from, 0, (float) $amount]], $date, $source);
    }

    /** @param list<array{string, float|int, float|int}> $lines [account, debit, credit] */
    private function journal(array $lines, string $date = '2026-06-20', string $source = 'manual'): void
    {
        app(LedgerService::class)->postEntry(
            array_map(fn (array $l) => ['account_id' => $this->a[$l[0]]->id, 'debit' => $l[1], 'credit' => $l[2]], $lines),
            $date, 'Salary deposit', $source,
        );
    }

    private function analysis(array $week = self::JUNE_21): array
    {
        return app(WeeklyAnalysis::class)->build(app(WeeklyReport::class)->build($week['from'], $week['to']));
    }

    /** @return array<string, array> the analysis sections by key */
    private function sections(array $analysis): array
    {
        return array_column($analysis['sections'], null, 'key');
    }

    private function figures(array $section): array
    {
        return [$section['gross'], $section['expenditure'], $section['net']];
    }

    private function user(string $role = 'Finance Officer'): User
    {
        return User::factory()->create()->assignRole($role);
    }

    private function screen(array $week = self::JUNE_21): DOMXPath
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

    /** What one section of the analysis prints on screen. */
    private function printed(DOMXPath $page, string $section): string
    {
        return $this->text($page, '//*[@id="weekly-analysis"]//*[@data-section="' . $section . '"]');
    }

    private function download(array $week = self::JUNE_21): TestResponse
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

    private function weekEndingJune21(): void
    {
        $this->tx('4200', '9055.00');
        $this->tx('4101', '900.00');
        $this->tx('4102', '3022.00');
        $this->tx('4104', '635.00', '2026-06-16');
        $this->tx('5201', '6000.00');
        $this->tx('5307', '5551.00', '2026-06-18');
        $this->tx('4500', '5080.00');
        $this->tx('4405', '320.00');
        $this->tx('4404', '408.60');
        $this->tx('4408', '1900.00', '2026-06-17');
        foreach (['4407' => '100.00', '4403' => '281.00', '4402' => '160.00', '4401' => '12467.00', '4406' => '80.00', '4413' => '101.00'] as $code => $amount) {
            $this->tx((string) $code, $amount);
        }
        $this->tx('5315', '9280.00');   // the Men Ministry day
    }

    // ── A) week ending 21 June ────────────────────────────────

    public function test_a_the_week_ending_21_june_prints_exactly_the_workbook_figures(): void
    {
        $this->weekEndingJune21();

        $page = $this->screen();

        $this->assertStringStartsWith(
            'JUNE 2026 ANALYSIS RHEMA ASSEMBLY OF GOD - ATONSU CENTRAL P.O.BOX AH8072 AHINSAN KUMASI For the week ending 21st June, 2026 GH₵',
            $this->text($page, '//*[@id="weekly-analysis"]'),
        );
        $this->assertSame(
            'ATWIMA RURAL BANK A/C 51 WEEKLY TITHE 9,055.00 LESS 20% TITHE ON TITHE 1,811.00 80% TITHE REMAINING 7,244.00 '
            . 'OFFERINGS & OTHERS 1ST SERVICE 900.00 2ND SERVICE 3,022.00 TUESDAY 635.00 TOTAL OFFERING 4,557.00 '
            . 'GROSS INCOME 11,801.00 LESS EXPENDITURE 11,551.00 NET INCOME 250.00',
            $this->printed($page, 'akrb_51'),
        );
        $this->assertSame('ATWIMA KWANWOMA RURAL BANK ACCOUNT # 52 ' . self::EMPTY, $this->printed($page, 'akrb_52'));
        $this->assertSame('FIDELITY BANK ACCOUNT ' . self::EMPTY, $this->printed($page, 'fidelity'));
        $this->assertSame(
            'CREDIT UNION HARVEST ACCOUNT HARVEST PROCEEDS 0.00 PROJECT OFFERING 5,080.00 GROSS INCOME 5,080.00 LESS EXPENDITURE 0.00 NET INCOME 5,080.00',
            $this->printed($page, 'harvest'),
        );
        $this->assertSame('CREDIT UNION SCHOLARSHIP ACCOUNT SCHOLARSHIP FUND 0.00 ' . self::EMPTY, $this->printed($page, 'scholarship'));
        $this->assertSame('CREDIT UNION FUNERAL A/C FUNERAL DUES 320.00 GROSS INCOME 320.00 LESS EXPENDITURE 0.00 NET INCOME 320.00', $this->printed($page, 'funeral'));
        $this->assertSame(
            'CREDIT UNION SUNDAY SCHOOL A/C SUNDAY SCHOOL OFFERING 408.60 SUNDAY SCHOOL - BOOK SALES 0.00 GROSS INCOME 408.60 LESS EXPENDITURE 0.00 NET INCOME 408.60',
            $this->printed($page, 'sunday_school'),
        );
        $this->assertSame('WEDNESDAY PRAYER A/C PRAYER MEETING OFFERING 1,900.00 GROSS INCOME 1,900.00 LESS EXPENDITURE 0.00 NET INCOME 1,900.00', $this->printed($page, 'wednesday'));
        $this->assertSame('CREDIT UNION TITHE ON TITHE A/C 20% TITHE ON TITHE 1,811.00 GROSS INCOME 1,811.00 LESS EXPENDITURE 0.00 NET INCOME 1,811.00', $this->printed($page, 'tithe_on_tithe'));
        $this->assertSame('CREDIT UNION STATUTORY PAYMENT A/C ' . self::EMPTY, $this->printed($page, 'statutory'));
        $this->assertSame(
            'CREDIT UNION MERGED A/C (AUXILIARY GROUPS) WELFARE 100.00 CHILDREN CHURCH OFFERING 281.00 CHILD DEDICATION 0.00 HOUSE OF PRAISE A/G 0.00 '
            . "MARANATHA A/G 0.00 YOUTH MINISTRY 0.00 WOMEN MINISTRY 160.00 MEN MINISTRY 12,467.00 CHRIST AMBASSADORS (CA's) 80.00 UNKNOWN MOBILE MONEY LOCATION 101.00 "
            . 'MISSIONS DAY CELEBRATION 0.00 INTEREST RECEIVED 0.00 JOY FELLOWSHIP 0.00 GROSS INCOME 13,189.00 LESS EXPENDITURE 9,280.00 NET INCOME 3,909.00',
            $this->printed($page, 'auxiliary'),
        );
        $this->assertSame(
            'GROSS INCOME 34,509.60 LESS EXPENDITURES General payments from AKRB A/C #51 11,551.00 Auxiliary Groups 9,280.00 '
            . 'TOTAL EXPENDITURES 20,831.00 NET INCOME 13,678.60',
            $this->printed($page, 'bottom'),
        );
        $this->assertSame(
            ['akrb_51', 'akrb_52', 'fidelity', 'harvest', 'scholarship', 'funeral', 'sunday_school', 'wednesday', 'tithe_on_tithe', 'statutory', 'auxiliary', 'bottom'],
            array_map(fn ($n) => $n->getAttribute('data-section'), iterator_to_array($page->query('//*[@id="weekly-analysis"]//*[@data-section]'))),
        );
        $this->assertCount(0, $page->query('//*[@data-reconciliation]'));
        $this->assertCount(0, $page->query('//*[@data-transfers]'));
        $this->assertCount(1, $page->query('//*[@id="weekly-cover"]/following-sibling::*[@id="weekly-analysis"]'));
    }

    public function test_a_the_pdf_prints_the_same_figures(): void
    {
        $this->weekEndingJune21();

        $analysis = implode(' ', array_slice($this->pdfPages($this->download()), 2, 2));

        foreach (['JUNE 2026 ANALYSIS', 'For the week ending 21st June, 2026', '80% TITHE REMAINING 7,244.00', 'TOTAL OFFERING 4,557.00',
            'GROSS INCOME 11,801.00', 'LESS EXPENDITURE 11,551.00', 'NET INCOME 250.00', 'PROJECT OFFERING 5,080.00', 'FUNERAL DUES 320.00',
            'SUNDAY SCHOOL OFFERING 408.60', 'PRAYER MEETING OFFERING 1,900.00', '20% TITHE ON TITHE 1,811.00', 'GROSS INCOME 13,189.00',
            'LESS EXPENDITURE 9,280.00', 'NET INCOME 3,909.00', 'GROSS INCOME 34,509.60', 'TOTAL EXPENDITURES 20,831.00 NET INCOME 13,678.60'] as $words) {
            $this->assertStringContainsString($words, $analysis);
        }
    }

    // ── B) week ending 7 June ─────────────────────────────────

    public function test_b_the_week_ending_7_june(): void
    {
        $date = '2026-06-07';
        $this->tx('4200', '24225.00', $date);
        $this->tx('4101', '2000.00', $date);
        $this->tx('4102', '3000.00', $date);
        $this->tx('4104', '741.50', '2026-06-02');
        $this->tx('5201', '15000.00', $date);
        $this->tx('5310', '560.00', $date);
        $this->tx('4500', '5231.00', $date);
        $this->tx('4405', '1250.00', $date);
        $this->tx('4404', '365.00', $date);
        $this->tx('4408', '1338.00', '2026-06-03');
        $this->tx('4407', '1000.00', $date);
        $this->tx('4403', '191.70', $date);

        $analysis = $this->analysis(self::JUNE_7);
        $s = $this->sections($analysis);

        $this->assertSame(['total' => 24225.0, 'eighty' => 19380.0, 'twenty' => 4845.0], $s['akrb_51']['tithe']);
        $this->assertSame(5741.5, $s['akrb_51']['offerings']);
        $this->assertSame([25121.5, 15560.0, 9561.5], $this->figures($s['akrb_51']));
        $this->assertSame([5231.0, 0.0, 5231.0], $this->figures($s['harvest']));
        $this->assertSame([1250.0, 0.0, 1250.0], $this->figures($s['funeral']));
        $this->assertSame([365.0, 0.0, 365.0], $this->figures($s['sunday_school']));
        $this->assertSame([1338.0, 0.0, 1338.0], $this->figures($s['wednesday']));
        $this->assertSame([4845.0, 0.0, 4845.0], $this->figures($s['tithe_on_tithe']));
        $this->assertSame([1191.7, 0.0, 1191.7], $this->figures($s['auxiliary']));
        $this->assertSame([39342.2, 15560.0, 23782.2], [$analysis['gross'], $analysis['expenditure'], $analysis['net']]);
        $this->assertSame([['label' => 'General payments from AKRB A/C #51', 'amount' => 15560.0]], $analysis['paid']);
        $this->assertNull($analysis['other']);
        $this->assertSame([], $analysis['differences']);
        $this->assertSame('GROSS INCOME 39,342.20 LESS EXPENDITURES General payments from AKRB A/C #51 15,560.00 TOTAL EXPENDITURES 15,560.00 NET INCOME 23,782.20',
            $this->printed($this->screen(self::JUNE_7), 'bottom'));
    }

    // ── Placing money ─────────────────────────────────────────

    public function test_income_goes_to_its_section_wherever_it_was_received(): void
    {
        $lines = [
            'akrb_51' => ['4103' => 'JOINT SERVICE', '4105' => 'FRIDAY', '4712' => 'SEED SOWING', '4702' => 'FUNDRAISING', '4704' => 'WATCHNIGHT', '4411' => 'EXCHANGE OF PULPIT', '4412' => 'DONATION RECEIVED'],
            'harvest' => ['4300' => 'HARVEST PROCEEDS'], 'scholarship' => ['4707' => 'SCHOLARSHIP FUND'], 'sunday_school' => ['4708' => 'SUNDAY SCHOOL - BOOK SALES'],
            'auxiliary' => ['4409' => 'HOUSE OF PRAISE A/G', '4410' => 'MARANATHA A/G', '4703' => 'CHILD DEDICATION', '4709' => 'MISSIONS DAY CELEBRATION', '4711' => 'INTEREST RECEIVED', '4710' => 'JOY FELLOWSHIP'],
        ];
        $amount = 0;
        $expected = [];
        foreach ($lines as $section => $codes) {
            foreach ($codes as $code => $label) {
                // Received into a different church account each time: it makes no difference.
                $this->tx((string) $code, (string) ++$amount, cash: config('weekly_report.church_accounts')[$amount % 11]);
                $expected[$section][$label] = (float) $amount;
            }
        }

        $s = $this->sections($this->analysis());

        foreach ($expected as $section => $by) {
            $shown = array_column($s[$section]['lines'], 'amount', 'label');
            foreach ($by as $label => $value) {
                $this->assertSame($value, $shown[$label] ?? null, "{$section}: {$label}");
            }
        }
        $this->assertNull($this->analysis()['other']);
    }

    public function test_youth_ministry_is_treated_like_the_other_department_accounts(): void
    {
        $this->tx('4414', '75.50');

        $report = app(WeeklyReport::class)->build(self::JUNE_21['from'], self::JUNE_21['to']);
        $analysis = app(WeeklyAnalysis::class)->build($report);

        // its own line on the Weekly Returns, not the account's bare name
        $this->assertSame([['youth_ministry', 'Youth Ministry', 75.5]], array_map(fn ($l) => [$l['key'], $l['label'], $l['amount']], $report['receipts']));
        // in Auxiliary Groups on the Analysis page, not under "Other accounts"
        $auxiliary = $this->sections($analysis)['auxiliary'];
        $this->assertSame(75.5, array_column($auxiliary['lines'], 'amount', 'label')['YOUTH MINISTRY']);
        $this->assertSame([75.5, 0.0, 75.5], $this->figures($auxiliary));
        $this->assertNull($analysis['other']);
        $this->assertSame([], $analysis['differences']);
        $this->assertStringContainsString('MARANATHA A/G 0.00 YOUTH MINISTRY 75.50 WOMEN MINISTRY', $this->printed($this->screen(), 'auxiliary'));
    }

    public function test_every_department_account_has_a_line_on_both_pages(): void
    {
        $lines = fn (array $of) => collect($of)->flatMap(fn ($l) => $l['codes'] ?? [])->all();
        $returns = $lines(config('weekly_report.receipts'));
        $analysis = $lines(collect(config('weekly_report.analysis.sections'))->flatMap(fn ($s) => $s['lines'])->all());

        foreach (config('finance_types.accounts.Departments') as $code) {
            $this->assertContains($code, $returns, $code);
            $this->assertContains($code, $analysis, $code);
        }
    }

    public function test_revival_goes_to_ac_52_day_by_day(): void
    {
        $this->tx('4706', '70.00', '2026-06-15');
        $this->tx('4706', '5.00', '2026-06-15');
        $this->tx('4706', '30.00', '2026-06-19');
        $this->tx('5308', '40.00');

        $analysis = $this->analysis();
        $section = $this->sections($analysis)['akrb_52'];

        $this->assertSame([['label' => 'REVIVAL - MONDAY 15 JUN', 'amount' => 75.0], ['label' => 'REVIVAL - FRIDAY 19 JUN', 'amount' => 30.0]], $section['lines']);
        $this->assertSame([105.0, 40.0, 65.0], $this->figures($section));
        $this->assertSame([['label' => 'Revival expenses from AKRB A/C #52', 'amount' => 40.0]], $analysis['paid']);
    }

    public function test_expenses_follow_the_saved_list_when_paid_from_elsewhere(): void
    {
        $expected = [
            'akrb_51'     => ['5102', '5201', '5202', '5203', '5204', '5205', '5301', '5302', '5303', '5304', '5305', '5306', '5307', '5309', '5310', '5311', '5312', '5313', '5316', '1410'],
            'akrb_52'     => ['5308'],
            'scholarship' => ['5106'],
            'auxiliary'   => ['5101', '5103', '5104', '5105', '5314', '5315'],
        ];
        foreach ($expected as $codes) {
            foreach ($codes as $code) {
                $this->tx($code, '1.00', cash: '1100', more: ['category' => 'Expense']);
            }
        }

        $s = $this->sections($this->analysis());

        foreach ($expected as $section => $codes) {
            $this->assertSame((float) count($codes), $s[$section]['expenditure'], $section);
        }
        $this->assertNull($this->analysis()['other']);
    }

    public function test_an_expense_paid_from_a_church_account_belongs_to_that_account(): void
    {
        $this->tx('5201', '11.00', cash: '1527');   // a general expense paid from Tithe on Tithe
        $this->tx('5315', '22.00', cash: '1523');   // a department expense paid from A/C 51
        $this->tx('5999', '33.00', cash: '1522');   // not on any list, but paid from Fidelity
        $this->tx('5201', '44.00', cash: '1535');   // the second funeral account

        $analysis = $this->analysis();
        $s = $this->sections($analysis);

        $this->assertSame([11.0, 22.0, 33.0, 44.0], array_map(fn ($k) => $s[$k]['expenditure'], ['tithe_on_tithe', 'akrb_51', 'fidelity', 'funeral']));
        $this->assertSame(0.0, $s['auxiliary']['expenditure']);
        $this->assertNull($analysis['other']);
        $this->assertSame([], $analysis['differences']);
    }

    public function test_a_payment_out_of_two_accounts_is_shared_between_them(): void
    {
        $this->journal([['5201', 100, 0], ['1524', 0, 60], ['1100', 0, 40]]);
        $this->journal([['1523', 95, 0], ['5316', 5, 0], ['4101', 0, 100]]);   // a charge kept back from money coming in

        $analysis = $this->analysis();
        $s = $this->sections($analysis);

        $this->assertSame(60.0, $s['akrb_52']['expenditure']);                  // from its own account
        $this->assertSame(45.0, $s['akrb_51']['expenditure']);                  // 40 by the list, 5 kept back in A/C 51
        $this->assertSame([100.0, 105.0, -5.0], [$analysis['gross'], $analysis['expenditure'], $analysis['net']]);
        $this->assertSame([], $analysis['differences']);
    }

    public function test_money_on_no_list_appears_under_other_accounts(): void
    {
        $this->tx('4700', '50.00');
        $this->tx('5999', '25.00');                 // unlisted expense, paid from Cash on Hand
        $this->journal([['1100', 7, 0], ['2100', 0, 7]]);   // money borrowed

        $analysis = $this->analysis();

        $this->assertSame([['label' => 'A liability', 'amount' => 7.0], ['label' => 'Income 4700', 'amount' => 50.0]], $analysis['other']['lines']);
        $this->assertSame([['label' => 'Expense 5999', 'amount' => 25.0]], $analysis['other']['payments']);
        $this->assertSame([57.0, 25.0, 32.0], [$analysis['gross'], $analysis['expenditure'], $analysis['net']]);
        $this->assertSame([['label' => 'Other accounts', 'amount' => 25.0]], $analysis['paid']);
        $this->assertSame(
            'OTHER ACCOUNTS A liability 7.00 Income 4700 50.00 GROSS INCOME 57.00 Paid: Expense 5999 25.00 LESS EXPENDITURE 25.00 NET INCOME 32.00',
            $this->printed($this->screen(), 'other'),
        );
        $this->assertStringContainsString('OTHER ACCOUNTS A liability 7.00', implode(' ', $this->pdfPages($this->download())));
    }

    public function test_transfers_are_only_a_note(): void
    {
        $this->weekEndingJune21();
        $without = $this->analysis();

        $this->transfer('1523', '1522', '14497.10');                          // the salary deposit to Fidelity
        $this->transfer('1100', '1527', '1811.00', '2026-06-19', 'manual');   // the 20% banked
        $this->transfer('1100', '1523', '9.00', '2026-06-22');                // next week

        $with = $this->analysis();

        $this->assertSame([['2026-06-19', 'Cash on Hand', 'Account 1527', 1811.0], ['2026-06-20', 'Account 1523', 'Account 1522', 14497.1]],
            array_map(fn ($t) => [$t['date'], $t['from'], $t['to'], $t['amount']], $with['transfers']));
        $this->assertSame($without, array_replace($with, ['transfers' => []]));   // no figure moved
        $this->assertSame([34509.6, 20831.0, 13678.6], [$with['gross'], $with['expenditure'], $with['net']]);

        $note = 'TRANSFERS BETWEEN OWN ACCOUNTS (not income or expenditure) 19 Jun 2026: GHS 1,811.00 from Cash on Hand to Account 1527 '
            . '20 Jun 2026: GHS 14,497.10 from Account 1523 to Account 1522';
        $this->assertSame($note, $this->text($this->screen(), '//*[@data-transfers]'));
        $this->assertStringContainsString('20 Jun 2026: GHS 14,497.10 from Account 1523 to Account 1522', implode(' ', $this->pdfPages($this->download())));
    }

    // ── C) reconciliation, empty week, PDF, access ────────────

    public function test_c_it_reconciles_with_page_one_and_the_cover_note_on_a_mixed_week(): void
    {
        $this->weekEndingJune21();
        $this->tx('4700', '12.34');
        $this->tx('5999', '0.55', cash: '1536');
        $this->tx('4200', '0.03');                                            // makes the split uneven
        $this->tx('4101', '2.00', more: ['category' => 'Expense']);           // money paid out of income
        $this->tx('5104', '3.00', more: ['category' => 'Income']);            // income on an expense account
        $this->transfer('1100', '1523', '500.00');

        $report = app(WeeklyReport::class)->build(self::JUNE_21['from'], self::JUNE_21['to']);
        $analysis = app(WeeklyAnalysis::class)->build($report);

        $this->assertSame(
            [$report['total_receipts'], $report['total_payments'], $report['balance']],
            [$analysis['gross'], $analysis['expenditure'], $analysis['net']],
        );
        $this->assertSame([], $analysis['differences']);
        $cents = fn (array $items, string $key) => (int) round(array_sum(array_column($items, $key)) * 100);
        $parts = array_merge($analysis['sections'], $analysis['other'] ? [$analysis['other']] : []);
        $this->assertSame((int) round($analysis['gross'] * 100), $cents($parts, 'gross'));
        $this->assertSame((int) round($analysis['expenditure'] * 100), $cents($analysis['paid'], 'amount'));

        $page = $this->screen();
        $last = fn (string $query) => $this->text($page, $query . '/td[last()]');
        foreach (['gross' => 'total_receipts', 'expenditure' => 'total_payments', 'net' => 'balance'] as $row => $cover) {
            $this->assertSame($last('//*[@data-cover="' . $cover . '"]'), $last('//*[@data-section="bottom"]//tr[@data-total="' . $row . '"]'), $row);
        }
    }

    public function test_c_a_week_that_does_not_reconcile_warns_on_screen_only_and_still_shows(): void
    {
        $this->weekEndingJune21();
        // A mistake in the saved list: an account on two lines is counted twice.
        $sections = config('weekly_report.analysis.sections');
        $sections[3]['lines'][] = ['label' => 'ENGLISH AGAIN', 'codes' => ['4101']];
        config(['weekly_report.analysis.sections' => $sections]);

        $page = $this->screen();

        $warning = $this->text($page, '//*[@data-reconciliation]');
        $this->assertStringContainsString('does not agree with the Weekly Returns', $warning);
        $this->assertStringContainsString('GROSS INCOME / TOTAL RECEIPTS: analysis GHS 35,409.60, returns GHS 34,509.60', $warning);
        $this->assertStringContainsString('NET INCOME / CASH & CASH EQUIVALENT: analysis GHS 14,578.60, returns GHS 13,678.60', $warning);
        $this->assertStringNotContainsString('EXPENDITURES / TOTAL PAYMENTS', $warning);
        $this->assertStringContainsString('GROSS INCOME 35,409.60', $this->printed($page, 'bottom'));
        $this->assertCount(1, $page->query('//*[@id="weekly-returns"]'));

        $pdf = implode(' ', $this->pdfPages($this->download()));
        $this->assertStringNotContainsString('does not agree', $pdf);
        $this->assertStringContainsString('GROSS INCOME 35,409.60', $pdf);
    }

    public function test_c_an_empty_week(): void
    {
        $page = $this->screen();

        $this->assertSame(
            'ATWIMA RURAL BANK A/C 51 WEEKLY TITHE 0.00 LESS 20% TITHE ON TITHE 0.00 80% TITHE REMAINING 0.00 OFFERINGS & OTHERS TOTAL OFFERING 0.00 ' . self::EMPTY,
            $this->printed($page, 'akrb_51'),
        );
        $this->assertSame('GROSS INCOME 0.00 LESS EXPENDITURES None TOTAL EXPENDITURES 0.00 NET INCOME 0.00', $this->printed($page, 'bottom'));
        $this->assertCount(0, $page->query('//*[@data-section="other"]'));
        $this->assertCount(0, $page->query('//*[@data-reconciliation]'));
        $this->assertStringContainsString('TOTAL EXPENDITURES 0.00 NET INCOME 0.00', implode(' ', $this->pdfPages($this->download())));
    }

    public function test_c_the_pdf_runs_cover_note_bank_analysis_returns_then_notes_with_page_numbers(): void
    {
        $this->weekEndingJune21();

        $response = $this->download();
        $pages = $this->pdfPages($response);
        $count = preg_match_all('~/Type\s*/Page\b(?!s)~', $response->getContent());

        $this->assertCount($count, $pages);
        foreach ($pages as $i => $page) {
            $this->assertStringContainsString('Page ' . ($i + 1) . " of {$count}", $page);
        }
        $first = fn (string $words) => array_key_first(array_filter($pages, fn (string $p) => str_contains($p, $words)));
        $cover = $first('WEEKLY FINANCIAL REPORT');
        $analysis = $first('JUNE 2026 ANALYSIS');
        $returns = $first('STATEMENT OF WEEKLY RECEIPTS AND PAYMENTS');
        $notes = $first('NOTES TO WEEKLY RETURNS');

        $this->assertSame([0, 2, 4], [$cover, $analysis, $returns]);   // the bank page, then two pages of analysis
        $this->assertSame(5, $notes);
        $this->assertStringContainsString('NET INCOME 13,678.60', $pages[3]);
        $this->assertStringNotContainsString('STATEMENT OF', $pages[2] . $pages[3]);
    }

    public function test_c_access_is_unchanged(): void
    {
        foreach (['Super Admin', 'Finance Officer', 'Pastor', 'Office Staff'] as $role) {
            $this->actingAs($this->user($role))->get(route('finance.weekly-report', self::JUNE_21))->assertOk()->assertSee('JUNE 2026 ANALYSIS');
            $this->actingAs($this->user($role))->get(route('finance.weekly-report.pdf', self::JUNE_21))->assertOk();
        }
        foreach (Role::whereNotIn('name', ['Super Admin', 'Finance Officer', 'Pastor', 'Office Staff'])->pluck('name') as $role) {
            $user = $this->user($role);
            $this->actingAs($user)->get(route('finance.weekly-report', self::JUNE_21))->assertForbidden();
            $this->actingAs($user)->get(route('finance.weekly-report.pdf', self::JUNE_21))->assertForbidden();
        }
    }

    public function test_c_it_changes_no_data(): void
    {
        $this->weekEndingJune21();
        $this->transfer('1100', '1523', '500.00');
        $tables = ['transactions', 'journal_entries', 'journal_lines', 'accounts'];
        $before = array_map(fn ($t) => DB::table($t)->orderBy('id')->get()->toJson(), $tables);

        $this->screen();
        $this->download();

        $this->assertSame($before, array_map(fn ($t) => DB::table($t)->orderBy('id')->get()->toJson(), $tables));
    }

    public function test_the_saved_list_covers_the_church_accounts_and_uses_each_account_once(): void
    {
        $sections = collect(config('weekly_report.analysis.sections'));

        $this->assertEqualsCanonicalizing(array_merge(config('weekly_report.church_accounts'), ['1535']), $sections->pluck('accounts')->flatten()->all());
        $income = $sections->flatMap(fn ($s) => collect($s['lines'])->flatMap(fn ($l) => array_merge($l['codes'] ?? [], $l['names'] ?? [])));
        $this->assertSame($income->all(), $income->unique()->all());
        $this->assertNotContains('4200', $income);   // tithe is split instead
        $expense = $sections->flatMap(fn ($s) => array_merge($s['expense_codes'] ?? [], $s['expense_names'] ?? []));
        $this->assertSame($expense->all(), $expense->unique()->all());
        // Every expense account on the Weekly Returns' lines has a section.
        foreach (config('weekly_report.payments') as $line) {
            foreach (array_merge($line['codes'] ?? [], $line['names'] ?? []) as $account) {
                $this->assertContains($account, $expense, $line['label']);
            }
        }
    }
}
