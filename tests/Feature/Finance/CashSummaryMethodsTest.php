<?php

namespace Tests\Feature\Finance;

use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Receipts & Payments counts Cash and Mobile Money only. */
class CashSummaryMethodsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Account $income;
    private Account $expense;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = User::factory()->create()->assignRole('Super Admin');

        $this->income = Account::create(['code' => '4200', 'name' => 'Tithe', 'type' => 'Income', 'is_group' => false, 'is_active' => true, 'sort_order' => 4200]);
        $this->expense = Account::create(['code' => '5201', 'name' => 'General Expense', 'type' => 'Expense', 'is_group' => false, 'is_active' => true, 'sort_order' => 5201]);
    }

    /** A Confirmed receipt and a Confirmed payment by this method. */
    private function both(string $method, float $in, float $out): void
    {
        foreach ([['Income', $this->income, $in, 'Tithe'], ['Expense', $this->expense, $out, 'Expense']] as [$category, $account, $amount, $type]) {
            Transaction::create([
                'type' => $type, 'category' => $category, 'account_id' => $account->id, 'amount' => $amount,
                'transaction_date' => '2026-11-10', 'payment_method' => $method, 'status' => 'Confirmed',
            ]);
        }
    }

    private function page(): TestResponse
    {
        return $this->actingAs($this->admin)->get(route('finance.cash-summary', ['from' => '2026-11-01', 'to' => '2026-11-30']))->assertOk();
    }

    private function assertTotals(float $receipts, float $payments, float $net): void
    {
        $this->page()
            ->assertViewHas('totalReceipts', $receipts)
            ->assertViewHas('totalPayments', $payments)
            ->assertViewHas('netCash', $net);
    }

    public static function counted(): array
    {
        return ['Cash' => ['Cash'], 'Mobile Money' => ['Mobile Money']];
    }

    #[DataProvider('counted')]
    public function test_a_receipt_and_a_payment_by_this_method_count(string $method): void
    {
        $this->both($method, 100, 30);

        $this->assertTotals(100.0, 30.0, 70.0);
    }

    public static function leftOut(): array
    {
        return ['Cheque' => ['Cheque'], 'Bank Transfer' => ['Bank Transfer']];
    }

    #[DataProvider('leftOut')]
    public function test_a_receipt_and_a_payment_by_this_method_do_not_count(string $method): void
    {
        $this->both('Cash', 100, 30);
        $this->both('Mobile Money', 50, 5);
        $this->both($method, 1000, 400);

        $this->assertTotals(150.0, 35.0, 115.0);
    }

    public function test_the_pages_say_cash_and_mobile_money_only(): void
    {
        $this->page()->assertSee('Cash & Mobile Money only')->assertDontSee('Cheque only');

        $this->get(route('finance.reports-hub'))->assertOk()->assertSee('Cash & Mobile Money only')->assertDontSee('Cheque only');
    }
}
