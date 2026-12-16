<?php

namespace Tests\Feature\Finance;

use App\Models\Account;
use App\Models\Harvest;
use App\Models\Member;
use App\Models\PaymentReceipt;
use App\Models\Pledge;
use App\Models\PledgePurpose;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** The "Record several payments" screen and the page of a saved receipt. */
class MultiReceiptScreenTest extends TestCase
{
    use RefreshDatabase;

    private const TODAY = '2026-11-30';

    private User $admin;
    private Member $ama;
    private Harvest $harvest;

    /** @var array<string, Account> by code */
    private array $a = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::TODAY . ' 12:00:00');
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = User::factory()->create()->assignRole('Super Admin');

        $group = $this->account('1000', 'CURRENT ASSETS', 'Asset', true);
        $this->account('1100', 'Cash on Hand', 'Asset', false, $group->id);
        $this->account('4200', 'Tithe', 'Income');
        $this->account('4300', 'Harvest', 'Income');

        $this->ama = Member::create(['first_name' => 'Ama', 'last_name' => 'Mensah', 'phone' => '0241234567']);
        $this->harvest = Harvest::create(['name' => 'Harvest 2026', 'year' => 2026, 'target_amount' => 1000, 'status' => 'Active']);
        Pledge::create([
            'member_id' => $this->ama->id, 'pledge_purpose_id' => PledgePurpose::firstOrCreate(['name' => 'Harvest'])->id,
            'harvest_id' => $this->harvest->id, 'amount_pledged' => 500, 'date_pledged' => '2026-11-01', 'status' => 'Active',
        ]);
    }

    private function account(string $code, string $name, string $type, bool $group = false, ?int $parent = null): Account
    {
        return $this->a[$code] = Account::create(['code' => $code, 'name' => $name, 'type' => $type, 'parent_id' => $parent,
            'is_group' => $group, 'is_active' => true, 'sort_order' => (int) $code]);
    }

    private function form(string $harvestAmount = '200.00', ?string $token = null): array
    {
        return [
            'form_token' => $token ?? (string) Str::uuid(), 'member_id' => $this->ama->id, 'transaction_date' => self::TODAY,
            'payment_method' => 'Cash', 'cash_account_id' => $this->a['1100']->id,
            'lines' => [
                ['type' => 'Tithe', 'account_id' => $this->a['4200']->id, 'amount' => '500.00'],
                ['type' => 'Harvest', 'account_id' => $this->a['4300']->id, 'amount' => $harvestAmount, 'harvest_id' => $this->harvest->id],
            ],
        ];
    }

    private function submit(array $form): TestResponse
    {
        return $this->actingAs($this->admin)->from(route('finance.receipts.create'))->post(route('finance.receipts.store'), $form);
    }

    public function test_the_finance_list_has_the_button(): void
    {
        $this->actingAs($this->admin)->get(route('finance.index'))->assertOk()
            ->assertSee('Record several payments')->assertSee(route('finance.receipts.create'), false);
    }

    public function test_the_button_is_only_for_people_who_may_record(): void
    {
        $viewer = User::factory()->create();
        $viewer->givePermissionTo('view finance');

        $this->actingAs($viewer)->get(route('finance.index'))->assertOk()->assertDontSee('Record several payments');
        $this->actingAs($viewer)->get(route('finance.receipts.create'))->assertForbidden();
        $this->actingAs($viewer)->post(route('finance.receipts.store'), $this->form())->assertForbidden();
        $this->assertSame(0, Transaction::count());
    }

    public function test_the_form_opens_with_a_one_time_token_and_income_types_only(): void
    {
        $html = $this->actingAs($this->admin)->get(route('finance.receipts.create'))->assertOk()
            ->assertSee('name="form_token"', false)->assertSee('<option value="Tithe">', false)->assertSee('<option value="Harvest">', false)
            ->assertDontSee('<option value="Expense">', false)->getContent();

        $this->assertMatchesRegularExpression('/name="form_token" value="[0-9a-f-]{36}"/', $html);
        $this->assertStringContainsString('save.disabled = true', $html);
    }

    public function test_saving_opens_the_receipt_with_both_lines_and_the_total(): void
    {
        $response = $this->submit($this->form());

        $receipt = PaymentReceipt::sole();
        $response->assertSessionHasNoErrors()->assertRedirect(route('finance.receipts.show', $receipt));

        $lines = $receipt->lines()->get();
        $this->actingAs($this->admin)->get(route('finance.receipts.show', $receipt))->assertOk()
            ->assertSee($receipt->number)->assertSee($lines[0]->reference)->assertSee($lines[1]->reference)
            ->assertSee('Ama Mensah')->assertSee('1100 — Cash on Hand')->assertSee('700.00')->assertSee('balance GH₵ 300.00');
    }

    public function test_the_printout_has_every_line_its_txn_number_the_balance_and_the_total(): void
    {
        $this->submit($this->form());
        $receipt = PaymentReceipt::sole();
        $lines = $receipt->lines()->get();

        $this->actingAs($this->admin)->get(route('finance.receipts.print', $receipt))->assertOk()
            ->assertSeeInOrder([$receipt->number, 'Ama Mensah', 'Tithe', 'GHS 500.00', $lines[0]->reference,
                'Harvest', 'GHS 200.00', $lines[1]->reference, 'Balance remaining: GHS 300.00', 'Total Received', 'GHS 700.00'])
            ->assertDontSee('Voided');
    }

    public function test_a_voided_line_is_left_off_the_printout_and_the_total(): void
    {
        $this->submit($this->form());
        $receipt = PaymentReceipt::sole();
        $harvestLine = $receipt->lines()->get()[1];
        $harvestLine->delete();

        $this->actingAs($this->admin)->get(route('finance.receipts.print', $receipt))->assertOk()
            ->assertSee('GHS 500.00')->assertDontSee($harvestLine->reference)->assertDontSee('GHS 700.00');
    }

    public function test_a_lines_own_page_links_to_its_receipt(): void
    {
        $this->submit($this->form());
        $receipt = PaymentReceipt::sole();

        $this->actingAs($this->admin)->get(route('finance.show', $receipt->lines()->first()))->assertOk()
            ->assertSee('This payment is one line of receipt')->assertSee(route('finance.receipts.print', $receipt), false);
    }

    public function test_submitting_twice_opens_the_same_receipt(): void
    {
        $form = $this->form();
        $this->submit($form);
        $receipt = PaymentReceipt::sole();

        $this->submit($form)->assertRedirect(route('finance.receipts.show', $receipt))
            ->assertSessionHas('success', "This form was already saved as receipt {$receipt->number}. Nothing was recorded twice.");

        $this->assertSame([1, 2], [PaymentReceipt::count(), Transaction::count()]);
    }

    public function test_a_refused_receipt_comes_back_with_what_was_typed_and_the_reason_on_its_line(): void
    {
        $form = $this->form('650.00');

        $this->submit($form)->assertRedirect(route('finance.receipts.create'))->assertSessionHasErrors('lines.1.accept_increase');
        $this->assertSame([0, 0], [PaymentReceipt::count(), Transaction::count()]);

        $this->followingRedirects();
        $this->submit($form)->assertOk()
            ->assertSee('Nothing was saved. Please check the fields marked below.')
            ->assertSee($form['form_token'])->assertSee('650.00');
    }
}
