<?php

namespace Tests\Feature\WeeklyReport;

use App\Models\Account;
use App\Models\Loan;
use App\Models\LoanRepayment;
use App\Models\Member;
use App\Models\PaymentVoucher;
use App\Models\Transaction;
use App\Services\LedgerService;
use App\Services\TransactionLedger;
use App\Services\WeeklyReport\WeeklyReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

/** The weekly report figures, from made-up ledger data. Week: Monday 5 to Sunday 11 October 2026. */
class WeeklyReportTest extends TestCase
{
    use RefreshDatabase;

    private const FROM = '2026-10-05';
    private const TO = '2026-10-11';

    /** @var array<string, Account> by code */
    private array $a = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->account('1000', 'CURRENT ASSETS', 'Asset', null, true);
        foreach (config('weekly_report.church_accounts') as $code) {
            $this->account($code, "Church account {$code}", 'Asset', '1000');
        }
        $this->account('1100', 'Cash on Hand', 'Asset', '1000');
        $this->account('1200', 'Bank Account', 'Asset', '1000');
        $this->account('1410', 'Computers', 'Asset');
        $this->account('3200', 'Opening Balance Equity', 'Equity');

        foreach (['4101' => 'English Service', '4102' => 'Twi Service', '4103' => 'Joint Service', '4200' => 'Tithe',
            '4300' => 'Harvest Proceeds', '4500' => 'Project Offering', '4700' => 'Other Income', '4703' => 'Child Dedication'] as $code => $name) {
            $this->account((string) $code, $name, 'Income');
        }
        $this->account('4888', 'Seed Sowing', 'Income');   // not its usual code: found by name
        foreach (['5104' => 'Welfare', '5201' => 'General Expense', '5307' => 'Repairs'] as $code => $name) {
            $this->account((string) $code, $name, 'Expense');
        }
        $this->account('5999', 'Bank Charges', 'Expense'); // found by name
    }

    private function account(string $code, string $name, string $type, ?string $parent = null, bool $group = false): Account
    {
        return $this->a[$code] = Account::create([
            'code' => $code, 'name' => $name, 'type' => $type, 'parent_id' => $parent ? $this->a[$parent]->id : null,
            'is_group' => $group, 'is_active' => true, 'sort_order' => (int) $code,
        ]);
    }

    /** A transaction recorded the normal way: saved, then posted to the ledger. */
    private function tx(string $code, string $amount, string $date = '2026-10-07', string $cash = '1523', array $more = []): Transaction
    {
        $category = $this->a[$code]->type === 'Expense' ? 'Expense' : 'Income';
        $tx = Transaction::create($more + [
            'type' => $category === 'Expense' ? 'Expense' : 'Other', 'category' => $category, 'account_id' => $this->a[$code]->id,
            'amount' => $amount, 'transaction_date' => $date, 'payment_method' => 'Cash', 'status' => 'Confirmed',
        ]);
        app(TransactionLedger::class)->repost($tx, $this->a[$cash]->id);

        return $tx;
    }

    /** A ledger entry moving $amount from the credit account to the debit account. */
    private function entry(string $debit, string $credit, string $amount, ?string $source, string $date = '2026-10-07'): void
    {
        app(LedgerService::class)->postEntry([
            ['account_id' => $this->a[$debit]->id, 'debit' => (float) $amount, 'credit' => 0],
            ['account_id' => $this->a[$credit]->id, 'debit' => 0, 'credit' => (float) $amount],
        ], $date, "{$source} entry", $source);
    }

    private function report(string $from = self::FROM, string $to = self::TO): array
    {
        return app(WeeklyReport::class)->build($from, $to);
    }

    /** label => amount for one side */
    private function amounts(array $report, string $side): array
    {
        return array_column($report[$side], 'amount', 'label');
    }

    public function test_lines_and_totals_are_correct_and_in_workbook_order(): void
    {
        $this->tx('4500', '40.00');
        $this->tx('4103', '30.30');
        $this->tx('4101', '10.10');
        $this->tx('4102', '20.20');
        $this->tx('4300', '60.00', cash: '1100');
        $this->tx('4200', '500.00');
        $this->tx('4888', '15.00');
        $this->tx('5307', '75.50');
        $this->tx('5999', '4.25');
        $this->tx('5201', '20.00');

        $report = $this->report();

        $this->assertSame(
            ['Tithes' => 500.0, 'Main Offertory' => 60.6, 'Seed Sowing' => 15.0, 'Harvest & Project' => 100.0],
            $this->amounts($report, 'receipts'),
        );
        $this->assertSame(
            ['Repairs & Maintenance' => 75.5, 'General Expenses' => 20.0, 'Bank Charges' => 4.25],
            $this->amounts($report, 'payments'),
        );
        $this->assertSame(675.6, $report['total_receipts']);
        $this->assertSame(99.75, $report['total_payments']);
        $this->assertSame(575.85, $report['balance']);
        $this->assertSame([self::FROM, self::TO], [$report['from'], $report['to']]);

        $offertory = $report['receipts'][1];
        $this->assertSame('main_offertory', $offertory['key']);
        $this->assertEqualsCanonicalizing(['4101', '4102', '4103'], array_column($offertory['rows'], 'account_code'));
    }

    public function test_detail_rows_carry_date_description_voucher_number_giver_and_amount(): void
    {
        $member = Member::create(['first_name' => 'Ama', 'last_name' => 'Owusu']);
        $this->tx('4888', '15.00', '2026-10-06', more: ['member_id' => $member->id, 'description' => 'Seed']);
        $this->tx('4888', '5.00', '2026-10-08', more: ['payer_name' => 'A visitor']);
        $paid = $this->tx('5307', '75.50', '2026-10-09', more: ['payer_name' => 'The carpenter', 'description' => 'Voucher PV-1: benches']);
        PaymentVoucher::create([
            'voucher_no' => 'PV-1', 'voucher_date' => '2026-10-09', 'payee' => 'The carpenter', 'description' => 'benches', 'category' => 'Expense',
            'account_id' => $this->a['5307']->id, 'cash_account_id' => $this->a['1523']->id, 'amount' => '75.50',
            'payment_method' => 'Cash', 'status' => 'Paid', 'transaction_id' => $paid->id,
        ]);
        $member->delete();   // a removed member is still named on their gift

        $report = $this->report();
        $pick = fn (array $row) => [$row['date'], $row['description'], $row['voucher_no'], $row['giver'], $row['amount']];

        $this->assertSame(
            [['2026-10-06', 'Seed', null, 'Ama Owusu', 15.0], ['2026-10-08', $report['receipts'][0]['rows'][1]['description'], null, 'A visitor', 5.0]],
            array_map($pick, $report['receipts'][0]['rows']),
        );
        $this->assertSame([['2026-10-09', 'Voucher PV-1: benches', 'PV-1', 'The carpenter', 75.5]], array_map($pick, $report['payments'][0]['rows']));
    }

    public function test_transfers_between_own_accounts_and_opening_balances_are_neither_receipts_nor_payments(): void
    {
        $this->tx('4200', '100.00');
        $this->entry('1523', '1100', '900.00', 'bank_transfer');   // banking
        $this->entry('1524', '1523', '50.00', 'manual');           // a move entered as a journal
        $this->entry('1523', '3200', '5000.00', 'manual');         // opening balance against equity
        $this->entry('1524', '4700', '7000.00', 'opening_balance'); // marked as an opening balance
        $this->entry('5201', '1523', '8.00', 'opening_balance');

        $report = $this->report();

        $this->assertSame(['Tithes' => 100.0], $this->amounts($report, 'receipts'));
        $this->assertSame([], $report['payments']);
        $this->assertSame(100.0, $report['balance']);
    }

    public function test_other_money_in_and_out_of_the_ledger_is_counted(): void
    {
        $this->entry('1523', '4700', '12.00', 'manual');
        $this->entry('1410', '1523', '300.00', 'manual');   // bought an asset
        $this->entry('4700', '5201', '99.00', 'manual');    // no cash account: not money in or out

        $report = $this->report();

        $this->assertSame(['Other Income' => 12.0], $this->amounts($report, 'receipts'));
        $this->assertSame(['Computers' => 300.0], $this->amounts($report, 'payments'));
        $this->assertSame('manual entry', $report['receipts'][0]['rows'][0]['description']);
    }

    public function test_cancelled_pending_and_deleted_transactions_are_excluded(): void
    {
        $this->tx('4200', '100.00');
        // Each of these keeps its ledger entry, so only the transaction's state can exclude it.
        foreach (['Cancelled', 'Pending'] as $status) {
            DB::table('transactions')->where('id', $this->tx('4200', '40.00')->id)->update(['status' => $status]);
        }
        DB::table('transactions')->where('id', $this->tx('4200', '25.00')->id)->update(['deleted_at' => now()]);
        DB::table('transactions')->where('id', $this->tx('5201', '9.00')->id)->update(['status' => 'Cancelled']);
        // ...and one voided the normal way.
        $this->tx('4200', '3.00')->delete();

        $report = $this->report();

        $this->assertSame(100.0, $report['total_receipts']);
        $this->assertSame(0.0, $report['total_payments']);
        $this->assertCount(1, $report['receipts'][0]['rows']);
    }

    public function test_a_loan_repayment_is_a_payment_only_while_its_transaction_counts(): void
    {
        $this->account('2100', 'Loan from the credit union', 'Liability');
        $tx = $this->tx('4500', '200.00');
        $loan = Loan::create([
            'lender' => 'CU', 'liability_account_id' => $this->a['2100']->id, 'opening_balance' => 1000, 'opening_date' => '2026-01-01',
            'opening_counter_account_id' => $this->a['3200']->id, 'repayment_start_date' => '2026-01-01', 'counted_types' => ['Nothing'],
        ]);
        $repayment = LoanRepayment::create(['loan_id' => $loan->id, 'transaction_id' => $tx->id, 'transaction_amount' => 200, 'amount_applied' => 150]);
        app(LedgerService::class)->postEntry([
            ['account_id' => $this->a['2100']->id, 'debit' => 150, 'credit' => 0],
            ['account_id' => $this->a['1523']->id, 'debit' => 0, 'credit' => 150],
        ], '2026-10-07', 'Loan repayment', 'loan_repayment', $repayment->id);

        $this->assertSame(['Loan from the credit union' => 150.0], $this->amounts($this->report(), 'payments'));

        DB::table('transactions')->where('id', $tx->id)->update(['status' => 'Cancelled']);
        $this->assertSame([], $this->report()['payments']);
    }

    public function test_the_date_range_includes_both_ends(): void
    {
        $this->tx('4200', '1.00', '2026-10-04');
        $this->tx('4200', '2.00', self::FROM);
        $this->tx('4200', '4.00', self::TO);
        $this->tx('4200', '8.00', '2026-10-12');

        $this->assertSame(6.0, $this->report()['total_receipts']);
        $this->assertSame(2.0, $this->report(self::FROM, self::FROM)['total_receipts']);
        $this->assertSame(15.0, $this->report('2026-10-04', '2026-10-12')['total_receipts']);
    }

    public function test_the_ledger_entry_date_decides_the_week(): void
    {
        $tx = $this->tx('4200', '10.00', '2026-10-07');
        DB::table('transactions')->where('id', $tx->id)->update(['transaction_date' => '2026-09-01']);

        $this->assertSame(10.0, $this->report()['total_receipts']);
    }

    public function test_a_from_date_after_the_to_date_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->report(self::TO, self::FROM);
    }

    public function test_an_account_in_no_line_appears_under_its_own_name_after_the_lines(): void
    {
        $this->tx('4703', '33.00');
        $this->tx('4200', '10.00');
        $this->tx('5104', '12.00');

        $report = $this->report();

        $this->assertSame(['Tithes' => 10.0, 'Child Dedication' => 33.0], $this->amounts($report, 'receipts'));
        $this->assertNull($report['receipts'][1]['key']);
        $this->assertSame(['Welfare' => 12.0], $this->amounts($report, 'payments'));
        $this->assertSame(43.0, $report['total_receipts']);
    }

    public function test_money_on_the_unexpected_side_of_an_account_is_still_shown(): void
    {
        $this->entry('1523', '5307', '6.00', 'manual');   // money back on an expense account
        $this->entry('4200', '1523', '2.00', 'manual');   // money returned from tithes

        $report = $this->report();

        $this->assertSame(['Repairs' => 6.0], $this->amounts($report, 'receipts'));
        $this->assertSame(['Tithe' => 2.0], $this->amounts($report, 'payments'));
    }

    public function test_the_tithe_split_adds_up_to_the_tithe_total(): void
    {
        $this->assertSame(['total' => 0.0, 'eighty' => 0.0, 'twenty' => 0.0], $this->report()['tithe']);

        $this->tx('4200', '1000.01');
        $this->tx('4200', '0.02');
        $tithe = $this->report()['tithe'];

        $this->assertSame(['total' => 1000.03, 'eighty' => 800.02, 'twenty' => 200.01], $tithe);

        foreach (['0.01', '0.03', '333.33', '12345.67'] as $i => $amount) {
            $date = "2026-11-0" . ($i + 1);
            $this->tx('4200', $amount, $date);
            $split = $this->report($date, $date)['tithe'];

            $this->assertSame((int) round($amount * 100), (int) round($split['eighty'] * 100) + (int) round($split['twenty'] * 100), $amount);
        }
    }

    public function test_a_clean_week_has_no_checks(): void
    {
        $this->tx('4200', '100.00');
        $this->tx('5201', '10.00');
        $this->entry('1524', '1523', '5.00', 'bank_transfer');

        $this->assertSame(
            ['no_ledger_entry' => [], 'income_on_expense_account' => [], 'payments_on_income_account' => [], 'outside_accounts' => []],
            $this->report()['checks'],
        );
    }

    public function test_check_payments_recorded_on_income_accounts(): void
    {
        $wrong = $this->tx('4200', '15.00', more: ['category' => 'Expense', 'type' => 'Expense']);
        $this->entry('4700', '1523', '2.00', 'manual');       // a journal paying money out of income
        $this->tx('4200', '100.00');                          // a real tithe
        $this->tx('5201', '10.00');                           // a real expense
        $this->tx('4500', '8.00', '2026-10-12', more: ['category' => 'Expense']); // outside the week

        $report = $this->report();
        $found = $report['checks']['payments_on_income_account'];

        $this->assertSame([['4200', 15.0, $wrong->id], ['4700', 2.0, null]], array_map(fn ($r) => [$r['account_code'], $r['amount'], $r['transaction_id']], $found));
        $this->assertSame($wrong->reference, $found[0]['reference']);
        $this->assertSame(['General Expenses' => 10.0, 'Tithe' => 15.0, 'Other Income' => 2.0], $this->amounts($report, 'payments'));
        $this->assertSame(100.0, $report['total_receipts']);
    }

    public function test_check_confirmed_transactions_with_no_ledger_entry(): void
    {
        $this->tx('4200', '100.00');
        $make = fn (string $status, string $date) => Transaction::create([
            'type' => 'Tithe', 'category' => 'Income', 'account_id' => $this->a['4200']->id, 'amount' => '7.00',
            'transaction_date' => $date, 'payment_method' => 'Cash', 'status' => $status,
        ]);
        $missing = $make('Confirmed', self::TO);
        $make('Pending', '2026-10-07');
        $make('Cancelled', '2026-10-07');
        $make('Confirmed', '2026-10-12');
        $make('Confirmed', '2026-10-07')->delete();

        $report = $this->report();

        $this->assertSame([$missing->id], array_column($report['checks']['no_ledger_entry'], 'transaction_id'));
        $this->assertSame(7.0, $report['checks']['no_ledger_entry'][0]['amount']);
        $this->assertSame(100.0, $report['total_receipts']);
    }

    public function test_check_income_entries_on_expense_accounts(): void
    {
        $wrong = $this->tx('5104', '20.00', more: ['category' => 'Income', 'type' => 'Other']);
        $this->tx('5104', '30.00');   // a real welfare payment

        $report = $this->report();

        $this->assertSame([$wrong->id], array_column($report['checks']['income_on_expense_account'], 'transaction_id'));
        $this->assertSame('5104', $report['checks']['income_on_expense_account'][0]['account_code']);
        $this->assertSame(['Welfare' => 20.0], $this->amounts($report, 'receipts'));
    }

    public function test_check_money_in_cash_or_bank_accounts_outside_the_church_accounts(): void
    {
        $this->account('1521', 'Petty Cash', 'Asset', '1000');
        $received = $this->tx('4200', '100.00', cash: '1200');
        $this->tx('5201', '10.00', cash: '1200');
        $this->entry('1523', '1200', '60.00', 'bank_transfer');
        $this->tx('4200', '5.00', cash: '1521');
        $this->tx('4200', '1.00');                             // a church account: not reported
        $this->tx('4200', '9.00', cash: '1100');               // Cash on Hand: expected, not reported
        $this->entry('1200', '3200', '800.00', 'manual');      // opening balance: not reported

        $found = $this->report()['checks']['outside_accounts'];

        $this->assertSame(
            [['1200', 'Bank Account', 100.0, 70.0, 3], ['1521', 'Petty Cash', 5.0, 0.0, 1]],
            array_map(fn ($a) => [$a['account_code'], $a['account_name'], $a['money_in'], $a['money_out'], count($a['entries'])], $found),
        );
        $first = $found[0]['entries'][0];
        $this->assertSame(['2026-10-07', $received->reference, 100.0, 0.0, $received->id], [$first['date'], $first['reference'], $first['money_in'], $first['money_out'], $first['transaction_id']]);
        $this->assertSame('bank_transfer', $found[0]['entries'][2]['source_type']);
    }

    public function test_building_the_report_changes_nothing(): void
    {
        $this->tx('4200', '100.00');
        $writes = [];
        DB::listen(function ($query) use (&$writes) {
            if (! str_starts_with(strtolower(ltrim($query->sql)), 'select')) {
                $writes[] = $query->sql;
            }
        });

        $this->report();

        $this->assertSame([], $writes);
    }

    public function test_a_database_without_the_loan_tables_can_still_report(): void
    {
        $this->tx('4200', '100.00');
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $this->report();

        $this->assertSame([], array_values(array_filter($queries, fn ($sql) => str_contains($sql, 'loan'))));
    }

    public function test_the_line_list_uses_each_account_once(): void
    {
        $uses = [];
        foreach (['receipts', 'payments'] as $side) {
            $keys = array_column(config("weekly_report.{$side}"), 'key');
            $this->assertSame($keys, array_unique($keys));
            foreach (config("weekly_report.{$side}") as $line) {
                array_push($uses, ...($line['codes'] ?? []), ...($line['names'] ?? []));
            }
        }

        $this->assertSame($uses, array_unique($uses));
        $this->assertCount(11, array_unique(config('weekly_report.church_accounts')));
    }
}
