<?php

namespace Tests\Feature\FinanceHistory;

use App\Models\Account;
use App\Models\FinanceHistoryImport;
use App\Models\FinanceHistoryLine;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Loan;
use App\Models\LoanRepayment;
use App\Models\Transaction;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

/** The history CSV: what it accepts, what it refuses, and that it writes only the two history tables. */
class FinanceHistoryImporterTest extends HistoryTestCase
{
    public function test_a_good_file_adds_up_to_the_workbook_totals(): void
    {
        $parsed = $this->importer()->parse($this->csv());

        $this->assertSame([], $parsed['errors']);
        $this->assertSame([1, 2], $parsed['months']);
        $this->assertSame([495000, 165000, 330000], [$parsed['income'], $parsed['expense'], $parsed['balance']]);
        $this->assertSame(17, $parsed['lines']);
    }

    /** @return array<string, array{array<string, string>, array<int, string>, string}> */
    public static function badFiles(): array
    {
        return [
            'a wrong header'            => [['year,month,section,line,sub_line,amount' => 'year,month,section,line,amount'], [], 'first line must be exactly'],
            'a year that is not 2026'   => [['2026,2,income,Tithe,,1000.00' => '2025,2,income,Tithe,,1000.00'], [], 'year must be 2026'],
            'July'                      => [[], ['2026,7,income,Tithe,,10.00'], 'month must be 1 to 6'],
            'August'                    => [[], ['2026,8,income,Tithe,,10.00'], 'month must be 1 to 6'],
            'an unknown line'           => [[], ['2026,3,income,Mystery,,10.00'], 'is not one of the income lines'],
            'a bad section'             => [[], ['2026,3,receipts,Tithe,,10.00'], 'section must be income or expense'],
            'a negative amount'         => [[], ['2026,3,income,Tithe,,-10.00'], 'must not be negative'],
            'three decimals'            => [[], ['2026,3,income,Tithe,,10.005'], 'at most 2 decimals'],
            'a word for an amount'      => [[], ['2026,3,income,Tithe,,ten'], 'at most 2 decimals'],
            'the wrong column count'    => [[], ['2026,3,income,Tithe,10.00'], 'expected 6 columns'],
            'the same row twice'        => [[], ['2026,2,income,Tithe,,5.00'], 'repeats line'],
            'sub-lines that add up to more than the line' => [['2026,1,expense,Administration,Pension,100.00' => '2026,1,expense,Administration,Pension,150.00'], [], 'sub-lines add up to 450.00, which is more than the line (400.00)'],
            'sub-lines that add up to less than the line' => [['2026,1,expense,Administration,Pension,100.00' => '2026,1,expense,Administration,Pension,90.00'], [], 'sub-lines add up to 390.00, which is less than the line (400.00)'],
            'sub-lines with no line'    => [['2026,2,income,Tithe,,1000.00' => '2026,2,income,Tithe,Tithe Plus,1000.00'], [], 'has sub-lines but no row for the line itself'],
            'a Harvest line that does not mirror' => [['2026,1,expense,Harvest Proceeds,,500.00' => '2026,1,expense,Harvest Proceeds,,400.00'], [], 'must equal A3'],
            'a Project line that is missing' => [['2026,1,expense,Project Offering,,300.00' => '2026,1,expense,Project Offering,,0.00'], [], 'must equal A5'],
        ];
    }

    #[DataProvider('badFiles')]
    public function test_a_bad_file_is_refused_with_a_clear_message_and_nothing_is_written(array $replace, array $extra, string $message): void
    {
        $csv = $this->csv($replace, $extra);
        $parsed = $this->importer()->parse($csv);

        $this->assertNotSame([], $parsed['errors']);
        $this->assertStringContainsString($message, implode(' ', $parsed['errors']));

        try {
            $this->importer()->import($csv, self::EXPECTED, false, null, 'x');
            $this->fail('the import should have been refused');
        } catch (ValidationException) {
            $this->assertSame([0, 0], [FinanceHistoryImport::count(), FinanceHistoryLine::count()]);
        }
    }

    public function test_amounts_may_have_thousands_separators_and_the_file_may_have_a_bom_and_windows_line_endings(): void
    {
        $csv = "\xEF\xBB\xBF" . str_replace("\n", "\r\n", "year,month,section,line,sub_line,amount\n2026,1,income,Tithe,,\"1,234.50\"\n");
        $parsed = $this->importer()->parse($csv);

        $this->assertSame([], $parsed['errors']);
        $this->assertSame(123450, $parsed['income']);
    }

    public function test_the_import_only_goes_ahead_when_the_typed_totals_match(): void
    {
        foreach (['income' => 495001, 'expense' => 165001, 'balance' => 330001] as $key => $wrong) {
            try {
                $this->importer()->import($this->csv(), [$key => $wrong] + self::EXPECTED, false, null, 'x');
                $this->fail("a wrong {$key} total must stop the import");
            } catch (ValidationException $e) {
                $this->assertStringContainsString('does not match', $e->errors()['file'][0]);
            }
        }
        $this->assertSame(0, FinanceHistoryLine::count());

        $import = $this->importWorkbook();
        $this->assertSame([17, 495000, 165000, 'active'], [$import->row_count, $import->income_pesewas, $import->expense_pesewas, $import->status]);
        $this->assertSame(17, FinanceHistoryLine::count());
    }

    public function test_re_importing_months_that_are_already_in_is_refused_unless_replace_is_chosen(): void
    {
        $first = $this->importWorkbook();

        try {
            $this->importWorkbook();
            $this->fail('a second import of the same months must be refused');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('already imported', $e->errors()['file'][0]);
        }
        $this->assertSame([1, 17], [FinanceHistoryImport::count(), FinanceHistoryLine::count()]);

        $second = $this->importWorkbook(replace: true, label: 'Corrected workbook');

        $this->assertSame('superseded', $first->fresh()->status);
        $this->assertNotNull($first->fresh()->superseded_at);
        $this->assertSame('active', $second->fresh()->status);
        $this->assertSame(34, FinanceHistoryLine::count(), 'the superseded figures are kept, not deleted');
    }

    public function test_history_figures_cannot_be_edited_or_deleted(): void
    {
        $this->importWorkbook();
        $line = FinanceHistoryLine::first();

        $this->expectException(LogicException::class);
        $line->update(['amount_pesewas' => 1]);
    }

    public function test_deleting_a_history_figure_is_refused(): void
    {
        $this->importWorkbook();

        $this->expectException(LogicException::class);
        FinanceHistoryLine::first()->delete();
    }

    public function test_an_import_writes_only_the_history_tables(): void
    {
        $this->tx('Harvest', '4300', '100.00', date: '2026-09-01');
        $before = [Transaction::count(), JournalEntry::count(), JournalLine::count(), Account::count(), Loan::count(), LoanRepayment::count()];

        $this->importWorkbook();

        $this->assertSame($before, [Transaction::count(), JournalEntry::count(), JournalLine::count(), Account::count(), Loan::count(), LoanRepayment::count()]);
    }

    // ── the screen ────────────────────────────────────────────

    private function upload(string $action, array $over = [])
    {
        return $this->actingAs($this->user('Super Admin'))->post(route('finance.history.store'), $over + [
            'file' => UploadedFile::fake()->createWithContent('workbook.csv', $this->csv()),
            'label' => 'Workbook', 'income' => '4,950.00', 'expense' => '1,650.00', 'balance' => '3,300.00', 'action' => $action,
        ]);
    }

    public function test_only_super_admin_may_open_or_use_the_import_screen(): void
    {
        foreach (['Finance Officer', 'Pastor', 'Office Staff', 'HOD', 'Usher', 'Member'] as $role) {
            $user = $this->user($role);
            $this->actingAs($user)->get(route('finance.history'))->assertForbidden();
            $this->actingAs($user)->post(route('finance.history.store'), ['action' => 'import'])->assertForbidden();
        }
        $this->assertSame(0, FinanceHistoryImport::count());

        $this->actingAs($this->user('Super Admin'))->get(route('finance.history'))->assertOk()->assertSee('History import');
    }

    public function test_check_shows_the_totals_and_writes_nothing(): void
    {
        $this->upload('check')->assertOk()->assertSee('4,950.00')->assertSee('1,650.00')->assertSee('3,300.00')
            ->assertSee('The file matches the totals you typed. Nothing has been written yet.');

        $this->assertSame(0, FinanceHistoryLine::count());
    }

    public function test_check_says_when_the_typed_totals_do_not_match(): void
    {
        $this->upload('check', ['income' => '4,000.00'])->assertOk()->assertSee('Income does not match');
        $this->assertSame(0, FinanceHistoryLine::count());
    }

    public function test_import_writes_when_the_totals_match_and_refuses_when_they_do_not(): void
    {
        $this->upload('import', ['balance' => '1.00'])->assertSessionHasErrors('file');
        $this->assertSame(0, FinanceHistoryLine::count());

        $this->upload('import')->assertRedirect(route('finance.history'));
        $this->assertSame(17, FinanceHistoryLine::count());
    }

    public function test_replacing_needs_the_typed_word(): void
    {
        $this->importWorkbook();

        $this->upload('import')->assertSessionHasErrors('file');
        $this->upload('import', ['confirm' => 'replace me'])->assertSessionHasErrors('file');
        $this->assertSame(1, FinanceHistoryImport::count());

        $this->upload('import', ['confirm' => 'REPLACE'])->assertRedirect(route('finance.history'));
        $this->assertSame(['superseded', 'active'], FinanceHistoryImport::orderBy('id')->pluck('status')->all());
    }
}
