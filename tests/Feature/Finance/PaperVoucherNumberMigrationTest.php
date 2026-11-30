<?php

namespace Tests\Feature\Finance;

use App\Models\PaymentVoucher;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Migration 2026_11_30_100200_add_paper_voucher_no_to_payment_vouchers: up and down.
 * Changing a table ends the test's database transaction, so RefreshDatabase rebuilds the
 * test database before the next test.
 */
class PaperVoucherNumberMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): Migration
    {
        return require database_path('migrations/2026_11_30_100200_add_paper_voucher_no_to_payment_vouchers.php');
    }

    private function column(): ?array
    {
        return collect(Schema::getColumns('payment_vouchers'))->firstWhere('name', 'paper_voucher_no');
    }

    public function test_it_adds_an_empty_optional_column_and_rolls_back_without_touching_rows(): void
    {
        $this->assertSame(['varchar(30)', true, null], [$this->column()['type'], $this->column()['nullable'], $this->column()['default']]);

        $this->migration()->down();
        try {
            $this->assertFalse(Schema::hasColumn('payment_vouchers', 'paper_voucher_no'));
            DB::table('payment_vouchers')->insert([
                'voucher_no' => 'PV-00001', 'voucher_date' => '2026-10-07', 'payee' => 'Someone', 'description' => 'Before the column',
                'category' => 'Expense', 'amount' => '12.50', 'payment_method' => 'Cash', 'status' => 'Paid',
            ]);
            $before = (array) DB::table('payment_vouchers')->sole();

            $this->migration()->up();

            $after = (array) DB::table('payment_vouchers')->sole();
            $this->assertSame($before + ['paper_voucher_no' => null], $after);

            $this->migration()->down();
            $this->assertSame($before, (array) DB::table('payment_vouchers')->sole());
        } finally {
            if (! Schema::hasColumn('payment_vouchers', 'paper_voucher_no')) {
                $this->migration()->up();
            }
            PaymentVoucher::query()->delete();
        }
    }
}
