<?php

namespace Tests\Feature\Finance;

use App\Models\PaymentVoucher;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * Migration 2026_12_03_100000_add_transfer_to_voucher_category: up and down.
 * Changing a table ends the test's database transaction, so RefreshDatabase rebuilds the
 * test database before the next test.
 */
class BankTransferVoucherMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_03_100000_add_transfer_to_voucher_category.php');
    }

    private function type(): string
    {
        return collect(Schema::getColumns('payment_vouchers'))->firstWhere('name', 'category')['type'];
    }

    private function insert(string $no, string $category): void
    {
        DB::table('payment_vouchers')->insert([
            'voucher_no' => $no, 'voucher_date' => '2026-10-07', 'payee' => 'Someone', 'description' => 'A voucher',
            'category' => $category, 'amount' => '12.50', 'payment_method' => 'Cash', 'status' => 'Paid',
        ]);
    }

    private function rows(): array
    {
        return DB::table('payment_vouchers')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    public function test_it_adds_the_category_and_will_not_roll_back_while_a_transfer_exists(): void
    {
        try {
            $this->assertSame("enum('Expense','Asset','Transfer')", $this->type());

            $this->migration()->down();
            $this->assertSame("enum('Expense','Asset')", $this->type());
            $this->insert('PV-00001', 'Expense');
            $this->insert('PV-00002', 'Asset');
            $before = $this->rows();

            $this->migration()->up();
            $this->assertSame($before, $this->rows());

            $this->insert('PV-00003', 'Transfer');
            try {
                $this->migration()->down();
                $this->fail('Rolled back with a transfer voucher in the table.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('1 Bank Transfer voucher(s) exist', $e->getMessage());
            }
            $this->assertSame("enum('Expense','Asset','Transfer')", $this->type());
            $this->assertCount(3, $this->rows());

            DB::table('payment_vouchers')->where('category', 'Transfer')->delete();
            $this->migration()->down();
            $this->assertSame($before, $this->rows());
        } finally {
            PaymentVoucher::query()->delete();
            $this->migration()->up();
        }
    }
}
