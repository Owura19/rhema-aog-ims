<?php

namespace Tests\Feature\Finance;

use App\Models\Account;
use App\Models\Harvest;
use App\Models\JournalLine;
use App\Models\Member;
use App\Models\Pledge;
use App\Models\PledgePayment;
use App\Models\PledgePurpose;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Editing a pledge payment's transaction in Finance must not take the money off the pledge. */
class PledgePaymentFinanceEditTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Account $cash;
    private Member $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = User::factory()->create()->assignRole('Super Admin');

        $group      = Account::create(['code' => '1000', 'name' => 'CURRENT ASSETS', 'type' => 'Asset', 'is_group' => true, 'is_active' => true, 'sort_order' => 1000]);
        $this->cash = Account::create(['code' => '1100', 'name' => 'Cash on Hand', 'type' => 'Asset', 'parent_id' => $group->id, 'is_group' => false, 'is_active' => true, 'sort_order' => 1110]);
        Account::firstOrCreate(['code' => '4300'], ['name' => 'Harvest Proceeds', 'type' => 'Income', 'is_group' => false, 'is_active' => true, 'sort_order' => 4300]);
        Account::firstOrCreate(['code' => '4700'], ['name' => 'Other Income', 'type' => 'Income', 'is_group' => false, 'is_active' => true, 'sort_order' => 4700]);

        $this->member = Member::create(['first_name' => 'Ama', 'last_name' => 'Mensah']);
    }

    /** What the pledge page saves a payment as. The legacy subclass runs every test on the old type. */
    protected string $expectedType = 'Harvest';

    /** Hook for the legacy subclass: turn the new record into an old-style one. */
    protected function afterRecorded(PledgePayment $payment): PledgePayment
    {
        return $payment;
    }

    private function pledge(string $purpose, array $more = []): Pledge
    {
        return Pledge::create($more + [
            'member_id' => $this->member->id, 'pledge_purpose_id' => PledgePurpose::firstOrCreate(['name' => $purpose])->id,
            'amount_pledged' => 500, 'date_pledged' => '2026-11-01', 'status' => 'Active',
        ]);
    }

    /** A GHS 200 payment recorded the normal way, which creates its Harvest transaction. */
    private function payment(Pledge $pledge): PledgePayment
    {
        $this->actingAs($this->admin)->post(route('pledges.payments.store', $pledge), [
            'amount' => '200.00', 'payment_date' => '2026-11-10', 'payment_method' => 'Cash',
        ])->assertSessionHasNoErrors();

        $payment = $this->afterRecorded(PledgePayment::sole());
        $this->assertSame($this->expectedType, $payment->transaction->type);
        $this->assertSame(300.0, $pledge->fresh()->balance);

        return $payment;
    }

    /** Saves the Finance edit form with the given changes, and expects it to be accepted. */
    private function edit(Transaction $transaction, array $changes): TestResponse
    {
        return $this->submit($transaction, $changes)
            ->assertSessionHasNoErrors()->assertRedirect(route('finance.show', $transaction));
    }

    /** Submits the Finance edit form as it is prefilled, with the given changes. */
    private function submit(Transaction $transaction, array $changes): TestResponse
    {
        $transaction = $transaction->fresh();

        return $this->actingAs($this->admin)->from(route('finance.edit', $transaction))->put(route('finance.update', $transaction), $changes + [
            'member_id'         => (string) $transaction->member_id,
            'payer_name'        => $transaction->payer_name,
            'church_service_id' => '',
            'type'              => $transaction->type,
            'subcategory'       => '',
            'category'          => $transaction->category,
            'cash_account_id'   => (string) $this->cash->id,
            'amount'            => (string) $transaction->amount,
            'transaction_date'  => $transaction->transaction_date->toDateString(),
            'payment_method'    => $transaction->payment_method,
            'status'            => $transaction->status,
            'description'       => $transaction->description,
        ]);
    }

    /** @return array{linked: bool, paid: float, balance: float} */
    private function state(PledgePayment $payment, Pledge $pledge): array
    {
        return [
            'linked'  => PledgePayment::whereKey($payment->id)->where('pledge_id', $pledge->id)
                ->where('transaction_id', $payment->transaction_id)->exists(),
            'paid'    => $pledge->fresh()->total_paid,
            'balance' => $pledge->fresh()->balance,
        ];
    }

    public function test_changing_only_the_note_in_finance_keeps_the_payment_on_its_pledge(): void
    {
        $pledge = $this->pledge('Building Project');
        $payment = $this->payment($pledge);

        $this->edit($payment->transaction, ['description' => 'Only the note changed']);

        $this->assertSame('Only the note changed', $payment->transaction->fresh()->description);
        $this->assertSame(['linked' => true, 'paid' => 200.0, 'balance' => 300.0], $this->state($payment, $pledge));
    }

    public function test_a_harvest_pledge_payment_made_on_the_pledge_page_also_stays_linked(): void
    {
        $harvest = Harvest::create(['name' => 'Test Harvest', 'year' => 2026, 'target_amount' => 1000, 'status' => 'Active']);
        $pledge = $this->pledge('Harvest', ['harvest_id' => $harvest->id]);
        $payment = $this->payment($pledge);

        $this->edit($payment->transaction, ['description' => 'Only the note changed']);

        $this->assertSame(['linked' => true, 'paid' => 200.0, 'balance' => 300.0], $this->state($payment, $pledge));
    }

    public function test_an_amount_change_in_finance_follows_to_the_pledge(): void
    {
        $pledge = $this->pledge('Building Project');
        $payment = $this->payment($pledge);

        $this->edit($payment->transaction, ['amount' => '250.00']);

        $this->assertSame('250.00', $payment->transaction->fresh()->amount);
        $this->assertSame('250.00', $payment->fresh()->amount);
        $this->assertSame(['linked' => true, 'paid' => 250.0, 'balance' => 250.0], $this->state($payment, $pledge));

        // Paying it off, and back again, moves the pledge's status with it.
        $this->edit($payment->transaction, ['amount' => '500.00']);
        $this->assertSame([0.0, 'Fulfilled'], [$pledge->fresh()->balance, $pledge->fresh()->status]);
        $this->edit($payment->transaction, ['amount' => '100.00']);
        $this->assertSame([400.0, 'Active'], [$pledge->fresh()->balance, $pledge->fresh()->status]);
    }

    public function test_date_and_payment_method_follow_to_the_pledge_payment(): void
    {
        $pledge = $this->pledge('Building Project');
        $payment = $this->payment($pledge);

        $this->edit($payment->transaction, ['transaction_date' => '2026-11-14', 'payment_method' => 'Mobile Money']);

        $payment = $payment->fresh();
        $this->assertSame(['2026-11-14', 'Mobile Money', '200.00'],
            [$payment->payment_date->toDateString(), $payment->payment_method, $payment->amount]);
        $this->assertSame(['linked' => true, 'paid' => 200.0, 'balance' => 300.0], $this->state($payment, $pledge));
    }

    public static function refusedChanges(): array
    {
        return [
            'cancelled' => [['status' => 'Cancelled']],
            'pending'   => [['status' => 'Pending']],
            'type'      => [['type' => 'Tithe']],
            'category'  => [['category' => 'Expense']],
        ];
    }

    #[DataProvider('refusedChanges')]
    public function test_status_type_and_category_changes_are_refused_and_nothing_is_saved(array $change): void
    {
        $pledge = $this->pledge('Building Project');
        $payment = $this->payment($pledge);
        $snapshot = fn () => [
            $payment->transaction->fresh()->only(['type', 'category', 'status', 'amount', 'description', 'payment_method']),
            $payment->fresh()->only(['amount', 'payment_method']),
            JournalLine::orderBy('id')->get(['account_id', 'debit', 'credit'])->toArray(),
        ];
        $before = $snapshot();

        // Other edits sent along with it must not be saved either.
        $this->submit($payment->transaction, $change + ['amount' => '999.00', 'description' => 'Should not be saved', 'payment_method' => 'Cheque'])
            ->assertRedirect(route('finance.edit', $payment->transaction))
            ->assertSessionHasErrors('pledge_payment');

        $this->assertSame($before, $snapshot());
        $this->assertSame(['linked' => true, 'paid' => 200.0, 'balance' => 300.0], $this->state($payment, $pledge));

        // Staff see why, on the edit page they are sent back to.
        $this->followingRedirects()->submit($payment->transaction, $change)->assertOk()
            ->assertSee("This is a payment on pledge {$pledge->reference}")
            ->assertSee('delete the payment from the pledge page instead');
    }

    public static function refusedPayerChanges(): array
    {
        return [
            'another member'     => ['member_id', 'another'],
            'member removed'     => ['member_id', ''],
            'payer name changed' => ['payer_name', 'Someone Else'],
            'payer name cleared' => ['payer_name', ''],
        ];
    }

    #[DataProvider('refusedPayerChanges')]
    public function test_member_and_payer_name_changes_are_refused_and_nothing_is_saved(string $field, string $value): void
    {
        $pledge = $this->pledge('Building Project');
        $payment = $this->payment($pledge);
        if ($value === 'another') {
            $value = (string) Member::create(['first_name' => 'Kofi', 'last_name' => 'Owusu'])->id;
        }
        $snapshot = fn () => [
            $payment->transaction->fresh()->only(['member_id', 'payer_name', 'amount', 'description']),
            $payment->fresh()->only(['pledge_id', 'amount']),
            JournalLine::orderBy('id')->get(['account_id', 'debit', 'credit'])->toArray(),
        ];
        $before = $snapshot();
        $change = [$field => $value, 'amount' => '999.00', 'description' => 'Should not be saved'];

        $this->submit($payment->transaction, $change)
            ->assertRedirect(route('finance.edit', $payment->transaction))
            ->assertSessionHasErrors('pledge_payment');

        $this->assertSame($before, $snapshot());
        $this->assertSame(['linked' => true, 'paid' => 200.0, 'balance' => 300.0], $this->state($payment, $pledge));

        $this->followingRedirects()->submit($payment->transaction, $change)->assertOk()
            ->assertSee("This is a payment on pledge {$pledge->reference}")
            ->assertSee('Delete the payment from the pledge page instead and record it again for the right member');
    }

    public function test_a_note_only_edit_works_for_a_pledger_who_is_not_a_member(): void
    {
        // Stored with stray spaces, which the form submission trims off: not a change of name.
        $pledge = $this->pledge('Building Project', ['member_id' => null, 'pledger_name' => ' Example Traders ']);
        $payment = $this->payment($pledge);

        $this->edit($payment->transaction, ['description' => 'Only the note changed']);

        $this->assertSame('Only the note changed', $payment->transaction->fresh()->description);
        $this->assertNull($payment->transaction->fresh()->member_id);
        $this->assertSame(['linked' => true, 'paid' => 200.0, 'balance' => 300.0], $this->state($payment, $pledge));
    }

    public function test_a_harvest_transaction_still_links_and_unlinks_as_before(): void
    {
        $harvest = Harvest::create(['name' => 'Test Harvest', 'year' => 2026, 'target_amount' => 1000, 'status' => 'Active']);
        $pledge = $this->pledge('Harvest', ['harvest_id' => $harvest->id]);
        $this->actingAs($this->admin)->post(route('finance.store'), [
            'type' => 'Harvest', 'harvest_id' => $harvest->id, 'member_id' => $this->member->id, 'cash_account_id' => $this->cash->id,
            'category' => 'Income', 'amount' => '100.00', 'transaction_date' => '2026-11-10', 'payment_method' => 'Cash', 'status' => 'Confirmed',
        ])->assertSessionHasNoErrors();
        $transaction = Transaction::sole();
        $harvestForm = ['harvest_id' => (string) $harvest->id, 'pledge_id' => (string) $pledge->id];
        $paid = fn () => [PledgePayment::where('transaction_id', $transaction->id)->count(), $pledge->fresh()->total_paid];
        $this->assertSame([1, 100.0], $paid());

        $this->edit($transaction, $harvestForm + ['amount' => '150.00']);       // the payment follows
        $this->assertSame([1, 150.0], $paid());

        $this->edit($transaction, ['type' => 'Offering']);                      // no longer harvest money
        $this->assertSame([0, 0.0], $paid());

        $this->edit($transaction, $harvestForm + ['type' => 'Harvest']);        // harvest money again
        $this->assertSame([1, 150.0], $paid());

        $this->edit($transaction, $harvestForm + ['status' => 'Cancelled']);    // cancelled
        $this->assertSame([0, 0.0], $paid());

        $this->edit($transaction, $harvestForm + ['status' => 'Confirmed']);
        $this->assertSame([1, 150.0], $paid());
    }
}
