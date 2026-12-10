<?php

namespace Tests\Feature\FinanceHistory;

use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Loan;
use App\Models\LoanAdjustment;
use App\Models\LoanEvent;
use App\Models\LoanRepayment;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TransactionLedger;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;

/**
 * The live loan counts Project Offering, Harvest and Pledge from 2026-11-20 and keeps doing so. Importing the
 * Jan-Jun history, and looking at the monthly report, must change nothing about the loan: not the balance, not
 * a repayment, not one journal entry.
 */
class FinanceHistoryLoanSafetyTest extends HistoryTestCase
{
    /** @var array<string, Account> */
    private array $a = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-20 10:00:00'));

        $this->a['4500'] = Account::where('code', '4500')->sole();
        $this->a['4300'] = Account::where('code', '4300')->sole();
        foreach (['1100', '1536', '2100'] as $code) {
            $this->a[$code] = Account::where('code', $code)->first() ?? $this->makeAccount($code);
        }
    }

    private function makeAccount(string $code): Account
    {
        return Account::create(['code' => $code, 'name' => "Account {$code}", 'type' => $code[0] === '2' ? 'Liability' : 'Asset', 'is_group' => false, 'is_active' => true, 'sort_order' => (int) $code]);
    }

    private function counted(string $type, string $code, float $amount, string $date): Transaction
    {
        $tx = Transaction::create(['type' => $type, 'category' => 'Income', 'amount' => $amount, 'transaction_date' => $date,
            'payment_method' => 'Cash', 'status' => 'Confirmed', 'account_id' => $this->a[$code]->id]);
        app(TransactionLedger::class)->repost($tx, $this->a['1100']->id);

        return $tx;
    }

    private function makeLoan(): Loan
    {
        $this->actingAs($this->user('Finance Officer'))->post(route('loans.store'), [
            'lender' => 'Test Credit Union', 'description' => 'Building loan', 'liability_account_id' => $this->a['2100']->id,
            'opening_balance' => '50000.00', 'opening_date' => '2026-11-20', 'opening_counter_account_id' => 'opening_equity',
            'repayment_start_date' => '2026-11-20', 'counted_types' => ['Project Offering', 'Harvest', 'Pledge'], 'repayment_source' => 'received',
            'confirmed' => '1',
        ])->assertSessionHasNoErrors();

        return Loan::latest('id')->firstOrFail();
    }

    /** Everything the loan is made of, and every journal entry, as plain data. */
    private function snapshot(Loan $loan): array
    {
        return [
            'balance'     => [$loan->fresh()->balance(), $loan->fresh()->repaidTotal(), $loan->fresh()->owedTotal()],
            'loan'        => Loan::orderBy('id')->get()->toArray(),
            'repayments'  => LoanRepayment::orderBy('id')->get()->toArray(),
            'adjustments' => LoanAdjustment::orderBy('id')->get()->toArray(),
            'events'      => LoanEvent::orderBy('id')->get()->toArray(),
            'entries'     => JournalEntry::orderBy('id')->get()->toArray(),
            'lines'       => JournalLine::orderBy('id')->get()->toArray(),
            'loan_entries' => JournalEntry::where('source_type', 'like', 'loan%')->count(),
            'transactions' => Transaction::orderBy('id')->get()->toArray(),
        ];
    }

    public function test_the_loan_is_identical_before_and_after_the_history_import_and_after_viewing_the_report(): void
    {
        $this->counted('Harvest', '4300', 1200, '2026-11-21');
        $this->counted('Project Offering', '4500', 800, '2026-11-22');
        $loan = $this->makeLoan();

        $before = $this->snapshot($loan);
        $this->assertGreaterThan(0, LoanRepayment::count(), 'the live Harvest and Project offerings repay the loan');
        $this->assertSame(48000.0, $before['balance'][0]);

        // The history import
        $this->actingAs($this->user('Super Admin'))->post(route('finance.history.store'), [
            'file' => UploadedFile::fake()->createWithContent('workbook.csv', $this->csv()),
            'label' => 'Workbook', 'income' => '4,950.00', 'expense' => '1,650.00', 'balance' => '3,300.00', 'action' => 'import',
        ])->assertRedirect(route('finance.history'));
        $this->assertSame($before, $this->snapshot($loan), 'after the import');

        // Looking at the report: screen and Excel
        $this->actingAs($this->user('Finance Officer'))->get(route('finance.monthly-ie', ['year' => 2026]))->assertOk();
        $this->actingAs($this->user('Finance Officer'))->get(route('finance.export', ['year' => 2026]))->assertOk()->streamedContent();
        $this->assertSame($before, $this->snapshot($loan), 'after viewing the report');

        // A replace import changes nothing about the loan either
        $this->importWorkbook(replace: true);
        $this->assertSame($before, $this->snapshot($loan), 'after a replace');
    }

    public function test_a_new_live_offering_still_repays_the_loan_with_the_history_in_place(): void
    {
        $loan = $this->makeLoan();
        $this->importWorkbook();
        $this->assertSame(50000.0, $loan->fresh()->balance());

        $this->counted('Harvest', '4300', 1000, '2026-11-25');   // live, after the import

        $this->assertSame(49000.0, $loan->fresh()->balance());
        $this->assertSame(1, LoanRepayment::count());
    }

    public function test_the_history_lines_are_not_transactions_so_the_loan_never_sees_them(): void
    {
        $loan = $this->makeLoan();
        $this->importWorkbook();

        $this->assertSame(0, Transaction::count());
        $this->assertSame(0, LoanRepayment::count());
        $this->assertSame(50000.0, $loan->fresh()->balance());
        $this->assertNotSame(0, $loan->fresh()->owedTotal());
    }
}
