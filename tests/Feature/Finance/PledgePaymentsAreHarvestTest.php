<?php

namespace Tests\Feature\Finance;

use App\Models\Account;
use App\Models\Harvest;
use App\Models\HarvestLinkEvent;
use App\Models\JournalLine;
use App\Models\Loan;
use App\Models\LoanRepayment;
use App\Models\Member;
use App\Models\Pledge;
use App\Models\PledgePayment;
use App\Models\PledgePurpose;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Loans\LoanService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * "Pledge" is no longer a transaction type: every payment taken on the pledge page is saved as
 * Harvest money on 4300 Harvest Proceeds, whatever the pledge's purpose. Old "Pledge" records stay.
 */
class PledgePaymentsAreHarvestTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Member $member;
    private Harvest $harvest;
    /** @var array<string, Account> */
    private array $a = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = User::factory()->create()->assignRole('Super Admin');

        $acc = function (string $code, string $name, string $type, ?string $parent = null, bool $group = false) {
            return $this->a[$code] = Account::create(['code' => $code, 'name' => $name, 'type' => $type, 'is_group' => $group, 'is_active' => true,
                'parent_id' => $parent ? $this->a[$parent]->id : null, 'sort_order' => (int) $code]);
        };
        $acc('1000', 'CURRENT ASSETS', 'Asset', null, true);
        $acc('1100', 'Cash on Hand', 'Asset', '1000');
        $acc('2000', 'LIABILITIES', 'Liability', null, true);
        $acc('2100', 'Loans Payable', 'Liability', '2000');
        $acc('4300', 'Harvest Proceeds', 'Income');
        $acc('4500', 'Project Offering', 'Income');
        $acc('4700', 'Other Income', 'Income');

        $this->member  = Member::create(['first_name' => 'Ama', 'last_name' => 'Mensah']);
        $this->harvest = Harvest::create(['name' => 'Harvest 2026', 'year' => 2026, 'target_amount' => 5000, 'status' => 'Active']);
    }

    /** A pledge; a purpose other than Harvest is one that posts somewhere else on its own. */
    private function pledge(string $purpose = 'Harvest', array $more = []): Pledge
    {
        $isHarvest = stripos($purpose, 'harvest') !== false;
        $p = PledgePurpose::firstOrCreate(['name' => $purpose], ['account_id' => $isHarvest ? null : $this->a['4500']->id]);

        return Pledge::create($more + [
            'member_id' => $this->member->id, 'pledge_purpose_id' => $p->id, 'harvest_id' => $isHarvest ? $this->harvest->id : null,
            'amount_pledged' => 500, 'date_pledged' => '2026-11-01', 'status' => 'Active',
        ]);
    }

    private function pay(Pledge $pledge, string $amount = '200.00', string $date = '2026-12-01'): PledgePayment
    {
        $this->actingAs($this->admin)->post(route('pledges.payments.store', $pledge), [
            'amount' => $amount, 'payment_date' => $date, 'payment_method' => 'Cash',
        ])->assertSessionHasNoErrors();

        return PledgePayment::latest('id')->firstOrFail();
    }

    private function submit(Transaction $tx, array $changes): TestResponse
    {
        $tx = $tx->fresh();

        return $this->actingAs($this->admin)->from(route('finance.edit', $tx))->put(route('finance.update', $tx), $changes + [
            'member_id' => (string) $tx->member_id, 'payer_name' => $tx->payer_name, 'church_service_id' => '', 'type' => $tx->type,
            'subcategory' => '', 'category' => $tx->category, 'cash_account_id' => (string) $this->a['1100']->id, 'amount' => (string) $tx->amount,
            'transaction_date' => $tx->transaction_date->toDateString(), 'payment_method' => $tx->payment_method, 'status' => $tx->status,
            'description' => $tx->description,
        ]);
    }

    private function net(string $code): float
    {
        $id = $this->a[$code]->id;

        return round((float) JournalLine::where('account_id', $id)->sum('credit') - (float) JournalLine::where('account_id', $id)->sum('debit'), 2);
    }

    // ── what a pledge payment is saved as ──────────────────────────

    public static function purposes(): array
    {
        return ['Harvest' => ['Harvest'], 'Building Fund' => ['Building Fund'], 'Church Project' => ['Church Project'], 'Missions' => ['Missions'], 'Welfare' => ['Welfare']];
    }

    #[DataProvider('purposes')]
    public function test_a_pledge_payment_is_harvest_money_on_4300_whatever_the_purpose(string $purpose): void
    {
        $pledge = $this->pledge($purpose);
        $payment = $this->pay($pledge);

        $tx = $payment->transaction;
        $this->assertSame(['Harvest', 'Income', 'Confirmed', '200.00', $this->a['4300']->id], [$tx->type, $tx->category, $tx->status, $tx->amount, (int) $tx->account_id]);
        $this->assertSame($this->member->id, (int) $tx->member_id);
        $this->assertSame(200.0, $this->net('4300'));
        $this->assertSame(0.0, $this->net('4500'));   // the purpose's own account is not used
        $this->assertSame(200.0, round((float) JournalLine::where('account_id', $this->a['1100']->id)->sum('debit'), 2));
        $this->assertSame(0, Transaction::where('type', 'Pledge')->count());
        $this->assertSame(300.0, $pledge->fresh()->balance);
    }

    public function test_the_payment_is_marked_as_made_on_the_pledge_page(): void
    {
        $payment = $this->pay($this->pledge());

        $event = HarvestLinkEvent::sole();
        $this->assertSame(['link', HarvestLinkEvent::SOURCE_PLEDGE_PAGE, $payment->id, $payment->transaction_id], [$event->action, $event->source, (int) $event->pledge_payment_id, (int) $event->transaction_id]);
        $this->assertTrue(HarvestLinkEvent::isPledgePagePayment($payment->id));

        // Not the review list's business: it is already on its pledge
        $this->assertFalse(HarvestLinkEvent::activeReviewLink($payment->id) instanceof HarvestLinkEvent);
        $this->actingAs($this->admin)->get(route('harvests.link-payments'))->assertOk()->assertDontSee($payment->transaction->reference);
    }

    // ── Finance may correct the money, not detach it ───────────────

    public static function detachingChanges(): array
    {
        return [
            'cancelled'    => [['status' => 'Cancelled']],
            'pending'      => [['status' => 'Pending']],
            'another type' => [['type' => 'Offering']],
            'expense'      => [['category' => 'Expense']],
            'no member'    => [['member_id' => '']],
            'payer name'   => [['payer_name' => 'Someone Else']],
        ];
    }

    #[DataProvider('detachingChanges')]
    public function test_a_pledge_payment_cannot_be_detached_in_finance(array $changes): void
    {
        foreach (['Harvest', 'Building Fund'] as $purpose) {
            $pledge = $this->pledge($purpose, ['amount_pledged' => 500]);
            $payment = $this->pay($pledge);

            $this->submit($payment->transaction, $changes)->assertSessionHasErrors('pledge_payment');

            $this->assertSame($payment->transaction_id, (int) PledgePayment::whereKey($payment->id)->value('transaction_id'), $purpose);
            $this->assertSame(200.0, $pledge->fresh()->total_paid, $purpose);
            $this->assertSame('Harvest', $payment->transaction->fresh()->type);
            $this->assertSame('Confirmed', $payment->transaction->fresh()->status);
        }
    }

    public function test_the_harvest_and_pledge_pickers_cannot_move_it(): void
    {
        $other = Harvest::create(['name' => 'Harvest 2027', 'year' => 2027, 'target_amount' => 100, 'status' => 'Active']);
        $pledge = $this->pledge();
        $payment = $this->pay($pledge);

        $this->submit($payment->transaction, ['harvest_id' => (string) $other->id])->assertSessionHasErrors('pledge_payment');
        $this->submit($payment->transaction, ['harvest_id' => (string) $this->harvest->id, 'pledge_id' => 'giver'])->assertSessionHasErrors('pledge_payment');

        $this->assertSame($pledge->id, (int) PledgePayment::whereKey($payment->id)->value('pledge_id'));
        $this->assertSame(0, Pledge::where('harvest_id', $other->id)->count());
    }

    public function test_amount_date_and_note_can_still_be_corrected_in_finance(): void
    {
        foreach (['Harvest', 'Building Fund'] as $purpose) {
            $pledge = $this->pledge($purpose);
            $payment = $this->pay($pledge);

            $this->submit($payment->transaction, [
                'amount' => '250.00', 'transaction_date' => '2026-12-02', 'description' => 'Corrected',
                'harvest_id' => (string) ($pledge->harvest_id ?? ''), 'pledge_id' => (string) $pledge->id,
            ])->assertSessionHasNoErrors();

            $this->assertSame(['250.00', '2026-12-02', 'Corrected'], [$payment->transaction->fresh()->amount, $payment->transaction->fresh()->transaction_date->toDateString(), $payment->transaction->fresh()->description], $purpose);
            $this->assertSame('250.00', $payment->fresh()->amount, $purpose);
            $this->assertSame(250.0, $pledge->fresh()->total_paid, $purpose);
            $this->assertSame(250.0 * ($purpose === 'Harvest' ? 1 : 2), $this->net('4300'), $purpose);   // the ledger follows the correction
        }
    }

    public function test_the_edit_page_opens_for_a_payment_on_a_pledge_with_no_harvest(): void
    {
        $payment = $this->pay($this->pledge('Building Fund'));

        $this->actingAs($this->admin)->get(route('finance.edit', $payment->transaction))->assertOk();
    }

    // ── Loan #1 ────────────────────────────────────────────────────

    private function loan(): Loan
    {
        $service = app(LoanService::class);

        return $service->create([
            'lender' => 'Test Credit Union', 'liability_account_id' => $this->a['2100']->id, 'opening_balance' => 1000,
            'opening_date' => '2026-11-20', 'opening_counter_account_id' => $service->openingEquityAccount()->id,
            'repayment_start_date' => '2026-11-20', 'counted_types' => Loan::DEFAULT_TYPES, 'repayment_source' => Loan::SOURCE_RECEIVED,
        ], $this->admin->id);
    }

    public function test_new_pledge_payments_repay_the_loan_but_old_pledge_type_ones_stay_out(): void
    {
        // An old one: type Pledge, dated inside the loan's window
        $old = Transaction::create([
            'type' => 'Pledge', 'account_id' => $this->a['4300']->id, 'category' => 'Income', 'amount' => 400, 'member_id' => $this->member->id,
            'transaction_date' => '2026-12-06', 'payment_method' => 'Cash', 'status' => 'Confirmed',
        ]);
        $loan = $this->loan();
        $this->assertSame(1000.0, $loan->fresh()->balance());
        $this->assertSame(0, LoanRepayment::count());

        // New ones count, however late they are entered: a 5 Dec payment entered after 6 Dec still counts
        $inside = $this->pay($this->pledge(), '100.00', '2026-12-05');
        $before = $this->pay($this->pledge('Building Fund'), '70.00', '2026-11-19');   // before the loan's start date

        $this->assertSame([$inside->transaction_id], LoanRepayment::pluck('transaction_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame(900.0, $loan->fresh()->balance());
        $this->assertFalse(LoanRepayment::where('transaction_id', $old->id)->exists());
        $this->assertFalse(LoanRepayment::where('transaction_id', $before->transaction_id)->exists());
        $this->assertSame('Pledge', $old->fresh()->type);   // never converted
    }

    public function test_changing_a_payments_date_into_the_loans_window_counts_it(): void
    {
        $loan = $this->loan();
        $payment = $this->pay($this->pledge(), '100.00', '2026-11-10');
        $this->assertSame(1000.0, $loan->fresh()->balance());

        $this->actingAs($this->admin)->patch(route('pledges.payments.update', [$payment->pledge, $payment]), [
            'amount' => '100.00', 'payment_date' => '2026-11-25', 'payment_method' => 'Cash',
        ])->assertSessionHasNoErrors();

        $this->assertSame(900.0, $loan->fresh()->balance());
    }

    // ── the type is gone from the choices ──────────────────────────

    public function test_pledge_is_not_offered_in_the_record_form_the_filters_or_the_loan_boxes(): void
    {
        $this->actingAs($this->admin)->get(route('finance.create'))->assertOk()->assertDontSee('value="Pledge"', false)->assertSee('value="Harvest"', false);
        $this->actingAs($this->admin)->get(route('finance.index'))->assertOk()->assertDontSee('value="Pledge"', false)->assertSee('value="Harvest"', false);
        $this->actingAs($this->admin)->get(route('loans.create'))->assertOk()->assertDontSee('value="Pledge"', false)->assertSee('value="Harvest"', false);
    }

    public function test_a_loan_that_already_counts_pledge_keeps_the_box_and_old_records_still_open(): void
    {
        $loan = $this->loan();
        $loan->forceFill(['counted_types' => ['Harvest', 'Pledge']])->save();
        $this->actingAs($this->admin)->get(route('loans.edit', $loan))->assertOk()->assertSee('value="Pledge"', false);

        $old = Transaction::create([
            'type' => 'Pledge', 'account_id' => $this->a['4300']->id, 'category' => 'Income', 'amount' => 50,
            'transaction_date' => '2026-12-06', 'payment_method' => 'Cash', 'status' => 'Confirmed',
        ]);
        $this->actingAs($this->admin)->get(route('finance.show', $old))->assertOk()->assertSee('Pledge');
        $this->actingAs($this->admin)->get(route('finance.edit', $old))->assertOk()->assertSee('value="Pledge"', false);
    }

    // ── the pledge forms ───────────────────────────────────────────

    public function test_new_pledges_offer_only_harvest_purposes_and_edit_keeps_the_pledges_own(): void
    {
        $harvestPurpose = PledgePurpose::firstOrCreate(['name' => 'Harvest 2026'], ['is_active' => true]);
        PledgePurpose::firstOrCreate(['name' => 'Building Fund'], ['is_active' => true])->update(['is_active' => true]);
        PledgePurpose::firstOrCreate(['name' => 'Missions'], ['is_active' => true])->update(['is_active' => true]);

        $this->actingAs($this->admin)->get(route('pledges.create'))->assertOk()
            ->assertSee('Harvest 2026')->assertDontSee('Building Fund')->assertDontSee('Missions');

        $old = $this->pledge('Building Fund');
        $this->actingAs($this->admin)->get(route('pledges.edit', $old))->assertOk()
            ->assertSee('Building Fund')->assertSee('Harvest 2026')->assertDontSee('Missions');

        $mine = Pledge::create(['member_id' => $this->member->id, 'pledge_purpose_id' => $harvestPurpose->id, 'harvest_id' => $this->harvest->id,
            'amount_pledged' => 100, 'date_pledged' => '2026-11-01', 'status' => 'Active']);
        $this->actingAs($this->admin)->get(route('pledges.edit', $mine))->assertOk()->assertDontSee('Building Fund');
    }
}
