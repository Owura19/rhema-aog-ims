<?php

namespace Tests\Feature\FinanceHistory;

use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Finance\FinanceHistoryImporter;
use Database\Seeders\ChartOfAccountsSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Shared fixtures: a small workbook (Jan and Feb 2026) that reconciles, and live money from August. */
abstract class HistoryTestCase extends TestCase
{
    use RefreshDatabase;

    /** Income 4,950.00 · expenditure 1,650.00 (incl. Harvest 500.00 and Project 300.00 repeated) · balance 3,300.00 */
    protected const EXPECTED = ['income' => 495000, 'expense' => 165000, 'balance' => 330000];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(ChartOfAccountsSeeder::class);
    }

    protected function csv(array $replace = [], array $extra = []): string
    {
        $lines = [
            'year,month,section,line,sub_line,amount',
            '2026,1,income,General Offering,,1000.00',
            '2026,1,income,Tithe,,2000.00',
            '2026,1,income,Harvest Proceeds,,500.00',
            '2026,1,income,Project Offering,,300.00',
            '2026,1,income,Others,,150.00',
            '2026,1,income,Others,Satellite Churches,100.00',
            '2026,1,income,Others,Seed Sowing,50.00',
            '2026,1,expense,Administration,,400.00',
            '2026,1,expense,Administration,Salaries,300.00',
            '2026,1,expense,Administration,Pension,100.00',
            '2026,1,expense,Departmentals,,200.00',
            '2026,1,expense,Departmentals,Funeral Dept,120.00',
            '2026,1,expense,Departmentals,Transport (Bus),80.00',
            '2026,1,expense,Harvest Proceeds,,500.00',
            '2026,1,expense,Project Offering,,300.00',
            '2026,2,income,Tithe,,1000.00',
            '2026,2,expense,Others,,250.00',
        ];
        $lines = array_map(fn ($line) => $replace[$line] ?? $line, $lines);

        return implode("\n", array_merge($lines, $extra)) . "\n";
    }

    protected function importer(): FinanceHistoryImporter
    {
        return app(FinanceHistoryImporter::class);
    }

    protected function importWorkbook(?string $csv = null, bool $replace = false, string $label = 'Workbook Jan–Jun 2026')
    {
        return $this->importer()->import($csv ?? $this->csv(), self::EXPECTED, $replace, null, $label);
    }

    protected function user(string $role): User
    {
        return User::factory()->create()->assignRole($role);
    }

    protected function tx(string $type, string $code, string $amount, string $category = 'Income', string $date = '2026-09-14'): Transaction
    {
        return Transaction::create(['type' => $type, 'category' => $category, 'account_id' => Account::where('code', $code)->sole()->id,
            'amount' => $amount, 'transaction_date' => $date, 'payment_method' => 'Cash', 'status' => 'Confirmed']);
    }
}
