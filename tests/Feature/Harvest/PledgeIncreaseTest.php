<?php

namespace Tests\Feature\Harvest;

use App\Models\Account;
use App\Models\Harvest;
use App\Models\HarvestLinkEvent;
use App\Models\JournalEntry;
use App\Models\Loan;
use App\Models\LoanRepayment;
use App\Models\Member;
use App\Models\Pledge;
use App\Models\PledgePayment;
use App\Models\PledgePurpose;
use App\Models\SmsLog;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Loans\LoanService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Paying more than a pledge's balance: it must be accepted, and then raises the pledge. */
class PledgeIncreaseTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Harvest $harvest;
    private Member $member;
    private Pledge $pledge;
    /** @var array<string, Account> by code */
    private array $a = [];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
        $this->travelTo(Carbon::parse('2026-11-30 12:00:00'));
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = User::factory()->create()->assignRole('Super Admin');

        foreach ([['1100', 'Cash on Hand', 'Asset'], ['2100', 'Loans Payable', 'Liability'], ['4300', 'Harvest', 'Income'], ['4700', 'Other Income', 'Income']] as [$code, $name, $type]) {
            $this->a[$code] = Account::create(['code' => $code, 'name' => $name, 'type' => $type, 'is_group' => false, 'is_active' => true, 'sort_order' => (int) $code]);
        }
        $this->harvest = Harvest::create(['name' => 'Year End Harvest', 'year' => 2026, 'target_amount' => 20000, 'pledge_opens' => '2026-08-01', 'harvest_date' => '2026-12-12', 'status' => 'Active']);
        $this->member = Member::create(['first_name' => 'Ama', 'last_name' => 'Sample', 'phone' => '0241234567']);
        $this->pledge = $this->pledge();
        $this->actingAs($this->admin);
    }

    private function pledge(float $amount = 5000, ?Member $member = null): Pledge
    {
        return Pledge::create([
            'member_id' => ($member ?? $this->member)->id, 'pledge_purpose_id' => PledgePurpose::where('name', 'Harvest')->value('id'),
            'harvest_id' => $this->harvest->id, 'amount_pledged' => $amount, 'date_pledged' => '2026-08-10', 'status' => 'Active',
        ]);
    }

    private function form(float $amount, array $more = []): array
    {
        return $more + [
            'type' => 'Harvest', 'category' => 'Income', 'account_id' => $this->a['4300']->id, 'cash_account_id' => $this->a['1100']->id,
            'amount' => (string) $amount, 'member_id' => $this->member->id, 'harvest_id' => $this->harvest->id,
            'transaction_date' => '2026-11-30', 'payment_method' => 'Cash', 'status' => 'Confirmed',
        ];
    }

    private function record(float $amount, array $more = []): Transaction
    {
        $this->post(route('finance.store'), $this->form($amount, $more))->assertSessionHasNoErrors()->assertRedirect();

        return Transaction::latest('id')->first();
    }

    private function edit(Transaction $tx, float $amount, array $more = []): TestResponse
    {
        return $this->put(route('finance.update', $tx), $this->form($amount, $more));
    }

    private function pay(float $amount, array $more = []): TestResponse
    {
        return $this->post(route('pledges.payments.store', $this->pledge), $more + ['amount' => $amount, 'payment_date' => '2026-11-30', 'payment_method' => 'Cash']);
    }

    private function editPayment(PledgePayment $payment, float $amount, array $more = []): TestResponse
    {
        return $this->patch(route('pledges.payments.update', [$this->pledge, $payment]), $more
            + ['amount' => $amount, 'payment_date' => $payment->payment_date->toDateString(), 'payment_method' => 'Cash']);
    }

    /** pledged, paid, status, and each payment's recorded increase (oldest first) */
    private function assertPledge(float $pledged, float $paid, string $status, array $increases): void
    {
        $pledge = $this->pledge->fresh();
        $this->assertSame([$pledged, $paid, $status], [(float) $pledge->amount_pledged, $pledge->total_paid, $pledge->status]);
        $this->assertSame($increases, PledgePayment::where('pledge_id', $pledge->id)->orderBy('id')->get()
            ->map(fn ($p) => $p->pledge_increase === null ? null : (float) $p->pledge_increase)->all());
    }

    private function nothingSaved(): void
    {
        $this->assertSame([0, 0, 0], [Transaction::count(), PledgePayment::count(), JournalEntry::where('source_type', 'transaction')->count()]);
        $this->assertPledge(5000.0, 0.0, 'Active', []);
    }

    private function lines(string $source = 'transaction'): array
    {
        return JournalEntry::where('source_type', $source)->get()->flatMap->lines
            ->map(fn ($l) => [$l->account->code, (float) $l->debit, (float) $l->credit])->all();
    }

    // ── recording ──────────────────────────────────────────────────

    public function test_the_finance_form_refuses_an_overpayment_that_was_not_accepted(): void
    {
        $this->post(route('finance.store'), $this->form(10000))->assertSessionHasErrors('accept_increase');

        $this->assertStringContainsString('from GHS 5,000.00 to GHS 10,000.00', session('errors')->first('accept_increase'));
        $this->nothingSaved();
    }

    public function test_the_pledge_page_refuses_an_overpayment_that_was_not_accepted(): void
    {
        $this->pay(10000)->assertSessionHasErrors('accept_increase');

        $this->nothingSaved();
        $this->assertSame(0, SmsLog::count());
    }

    public function test_an_accepted_overpayment_raises_the_pledge_and_everything_else_is_as_before(): void
    {
        $service = app(LoanService::class);
        $service->create([
            'lender' => 'Test Credit Union', 'liability_account_id' => $this->a['2100']->id, 'opening_balance' => 50000,
            'opening_date' => '2026-11-01', 'opening_counter_account_id' => $service->openingEquityAccount()->id,
            'repayment_start_date' => '2026-11-02', 'counted_types' => Loan::DEFAULT_TYPES, 'repayment_source' => Loan::SOURCE_RECEIVED,
        ], $this->admin->id);

        $this->record(10000, ['accept_increase' => '1']);

        $this->assertPledge(10000.0, 10000.0, 'Fulfilled', [5000.0]);
        $this->assertSame(100.0, (float) $this->pledge->fresh()->progress_percent);
        $this->assertSame(1, JournalEntry::where('source_type', 'transaction')->count());
        $this->assertSame([['1100', 10000.0, 0.0], ['4300', 0.0, 10000.0]], $this->lines());
        $this->assertSame([10000.0, 0.0], [(float) LoanRepayment::sole()->amount_applied, (float) LoanRepayment::sole()->surplus]);
        $this->assertStringContainsString('GHS 10,000.00 for Year End Harvest', SmsLog::sole()->message);
        $this->assertStringContainsString('Paid 10,000.00 of 10,000.00, bal 0.00', SmsLog::sole()->message);
    }

    public function test_the_pledge_page_raises_the_pledge_when_accepted_and_marks_the_payment(): void
    {
        $this->pay(10000, ['accept_increase' => '1'])->assertSessionHasNoErrors();

        $this->assertPledge(10000.0, 10000.0, 'Fulfilled', [5000.0]);
        $this->assertSame(1, JournalEntry::where('source_type', 'transaction')->count());
        $this->assertSame(10000.0, (float) JournalEntry::where('source_type', 'transaction')->sole()->lines->sum('debit'));
        $this->get(route('pledges.show', $this->pledge))->assertOk()->assertSee('Raised pledge by GHS 5,000.00');
    }

    public function test_a_payment_within_the_balance_needs_nothing_and_changes_nothing(): void
    {
        $this->record(2000);
        $this->pay(3000)->assertSessionHasNoErrors();

        $this->assertPledge(5000.0, 5000.0, 'Fulfilled', [null, null]);
        $this->get(route('pledges.show', $this->pledge))->assertDontSee('Raised pledge by');
    }

    public function test_ticking_the_box_without_overpaying_raises_nothing(): void
    {
        $this->record(2000, ['accept_increase' => '1']);

        $this->assertPledge(5000.0, 2000.0, 'Active', [null]);
    }

    // ── editing and removing ───────────────────────────────────────

    public function test_editing_a_transaction_up_needs_acceptance_and_down_takes_the_raise_back(): void
    {
        $tx = $this->record(4000);

        $this->edit($tx, 10000)->assertSessionHasErrors('accept_increase');
        $this->assertSame(4000.0, (float) $tx->fresh()->amount);
        $this->assertPledge(5000.0, 4000.0, 'Active', [null]);

        $this->edit($tx, 10000, ['accept_increase' => '1'])->assertSessionHasNoErrors();
        $this->assertPledge(10000.0, 10000.0, 'Fulfilled', [5000.0]);
        $this->assertSame([['1100', 10000.0, 0.0], ['4300', 0.0, 10000.0]], $this->lines());

        $this->edit($tx, 7000)->assertSessionHasNoErrors();
        $this->assertPledge(7000.0, 7000.0, 'Fulfilled', [2000.0]);

        $this->edit($tx, 3000)->assertSessionHasNoErrors();
        $this->assertPledge(5000.0, 3000.0, 'Active', [null]);
    }

    public function test_an_unchanged_amount_needs_no_new_acceptance(): void
    {
        $tx = $this->record(10000, ['accept_increase' => '1']);

        $this->edit($tx, 10000, ['payment_method' => 'Mobile Money'])->assertSessionHasNoErrors();

        $this->assertPledge(10000.0, 10000.0, 'Fulfilled', [5000.0]);
    }

    public function test_voiding_the_transaction_takes_the_raise_back(): void
    {
        $tx = $this->record(10000, ['accept_increase' => '1']);

        $this->delete(route('finance.destroy', $tx))->assertRedirect();

        $this->assertPledge(5000.0, 0.0, 'Active', []);
    }

    public function test_cancelling_the_transaction_takes_the_raise_back(): void
    {
        $tx = $this->record(10000, ['accept_increase' => '1']);

        $this->edit($tx, 10000, ['status' => 'Cancelled'])->assertSessionHasNoErrors();

        $this->assertPledge(5000.0, 0.0, 'Active', []);
    }

    public function test_the_pledge_page_edit_and_delete_follow_the_same_rule(): void
    {
        $this->pay(1000);
        $this->pay(2000);
        $second = PledgePayment::latest('id')->first();

        $this->editPayment($second, 6000)->assertSessionHasErrors('accept_increase');
        $this->assertPledge(5000.0, 3000.0, 'Active', [null, null]);

        $this->editPayment($second, 6000, ['accept_increase' => '1'])->assertSessionHasNoErrors();
        $this->assertPledge(7000.0, 7000.0, 'Fulfilled', [null, 2000.0]);

        $this->editPayment($second, 4500)->assertSessionHasNoErrors();
        $this->assertPledge(5500.0, 5500.0, 'Fulfilled', [null, 500.0]);

        $this->delete(route('pledges.payments.destroy', [$this->pledge, $second]))->assertRedirect();
        $this->assertPledge(5000.0, 1000.0, 'Active', [null]);
    }

    public function test_removing_an_earlier_payment_takes_back_a_raise_that_is_no_longer_needed(): void
    {
        $this->pay(3000);
        $first = PledgePayment::sole();
        $this->pay(4000, ['accept_increase' => '1']);
        $this->assertPledge(7000.0, 7000.0, 'Fulfilled', [null, 2000.0]);

        $this->delete(route('pledges.payments.destroy', [$this->pledge, $first]));

        $this->assertPledge(5000.0, 4000.0, 'Active', [null]);
    }

    public function test_two_raises_are_taken_back_one_at_a_time(): void
    {
        $this->pay(6000, ['accept_increase' => '1']);
        $this->post(route('pledges.payments.store', $this->pledge), ['amount' => 1500, 'payment_date' => '2026-11-30', 'payment_method' => 'Cash', 'accept_increase' => '1']);
        $this->assertPledge(7500.0, 7500.0, 'Fulfilled', [1000.0, 1500.0]);

        $this->delete(route('pledges.payments.destroy', [$this->pledge, PledgePayment::latest('id')->first()]));

        $this->assertPledge(6000.0, 6000.0, 'Fulfilled', [1000.0]);
    }

    public static function pledgePaymentTypes(): array
    {
        return ['saved as Harvest' => ['Harvest'], 'an older Pledge record' => ['Pledge']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('pledgePaymentTypes')]
    public function test_a_pledge_transaction_edited_in_finance_follows_the_rule(string $type): void
    {
        $this->pay(2000);
        if ($type === 'Pledge') {   // the old record: type Pledge, no pledge-page marker
            Transaction::query()->update(['type' => 'Pledge']);
            \App\Models\HarvestLinkEvent::query()->delete();
        }
        $tx = Transaction::sole();
        $data = ['type' => $type, 'category' => 'Income', 'status' => 'Confirmed', 'transaction_date' => '2026-11-30', 'payment_method' => 'Cash',
            'member_id' => $this->member->id, 'payer_name' => $tx->payer_name, 'cash_account_id' => $this->a['1100']->id];

        $this->put(route('finance.update', $tx), $data + ['amount' => '8000'])->assertSessionHasErrors('accept_increase');
        $this->assertPledge(5000.0, 2000.0, 'Active', [null]);

        $page = $this->get(route('finance.edit', $tx))->assertOk();
        if ($type === 'Pledge' || ! $this->pledge->harvest_id) {   // otherwise the harvest picker supplies the figures
            $page->assertSee('&quot;current&quot;:2000', false);
        }
        $this->put(route('finance.update', $tx), $data + ['amount' => '8000', 'accept_increase' => '1'])->assertSessionHasNoErrors();
        $this->assertPledge(8000.0, 8000.0, 'Fulfilled', [3000.0]);

        $this->put(route('finance.update', $tx), $data + ['amount' => '2000'])->assertSessionHasNoErrors();
        $this->assertPledge(5000.0, 2000.0, 'Active', [null]);
    }

    // ── what must not change ───────────────────────────────────────

    public function test_a_pledge_already_overpaid_is_left_as_it_is(): void
    {
        $this->pledge->payments()->create(['amount' => 4000, 'payment_date' => '2026-11-01', 'payment_method' => 'Cash']);
        $this->pledge->payments()->create(['amount' => 3000, 'payment_date' => '2026-11-02', 'payment_method' => 'Cash']);
        [$first, $second] = PledgePayment::orderBy('id')->get()->all();
        $this->assertPledge(5000.0, 7000.0, 'Fulfilled', [null, null]);

        $this->editPayment($second, 3000)->assertSessionHasNoErrors();   // date, method or note only
        $this->editPayment($second, 2500)->assertSessionHasNoErrors();
        $this->assertPledge(5000.0, 6500.0, 'Fulfilled', [null, null]);

        $this->delete(route('pledges.payments.destroy', [$this->pledge, $first]));
        $this->assertPledge(5000.0, 2500.0, 'Active', [null]);
    }

    public function test_a_pledged_amount_typed_by_hand_replaces_the_raise(): void
    {
        $this->pay(10000, ['accept_increase' => '1']);

        $this->patch(route('pledges.update', $this->pledge), [
            'member_id' => $this->member->id, 'pledge_purpose_id' => $this->pledge->pledge_purpose_id, 'harvest_id' => $this->harvest->id,
            'amount_pledged' => 12000, 'date_pledged' => '2026-08-10', 'status' => 'Active',
        ])->assertSessionHasNoErrors();
        $this->delete(route('pledges.payments.destroy', [$this->pledge, PledgePayment::sole()]));

        $this->assertPledge(12000.0, 0.0, 'Active', []);
    }

    // ── the link payments page and the forms ───────────────────────

    public function test_the_link_payments_page_follows_the_rule_and_unlinking_takes_the_raise_back(): void
    {
        $tx = Transaction::create(['type' => 'Harvest', 'account_id' => $this->a['4300']->id, 'category' => 'Income', 'amount' => 8000,
            'member_id' => $this->member->id, 'transaction_date' => '2026-11-20', 'payment_method' => 'Cash', 'status' => 'Confirmed']);
        $input = ['selected' => [$tx->id], 'rows' => [$tx->id => ['harvest_id' => $this->harvest->id, 'pledge' => (string) $this->pledge->id]]];

        $this->post(route('harvests.link-payments.preview'), $input)->assertOk()
            ->assertSee('name="accept_increase"', false)->assertSee('raises it from');

        $this->post(route('harvests.link-payments.store'), $input + ['confirmed' => '1'])->assertSessionHas('error');
        $this->assertSame(0, PledgePayment::count());

        $this->post(route('harvests.link-payments.store'), $input + ['confirmed' => '1', 'accept_increase' => '1'])->assertSessionHas('success');
        $this->assertPledge(8000.0, 8000.0, 'Fulfilled', [3000.0]);
        $this->assertSame(1, HarvestLinkEvent::where('action', 'link')->count());

        $this->delete(route('harvests.link-payments.unlink', PledgePayment::sole()))->assertSessionHas('success');
        $this->assertPledge(5000.0, 0.0, 'Active', []);
    }

    public function test_the_forms_carry_the_notice_and_the_picker_knows_the_payment_being_edited(): void
    {
        $this->get(route('finance.create'))->assertOk()->assertSee('Accept pledge increase');
        $this->get(route('pledges.show', $this->pledge))->assertOk()->assertSee('Accept pledge increase')->assertSee('&quot;pledged&quot;:5000', false);

        $tx = $this->record(2000);
        $this->get(route('finance.edit', $tx))->assertOk()->assertSee('Accept pledge increase');
        $this->get(route('pledges.payments.edit', [$this->pledge, PledgePayment::sole()]))->assertOk()->assertSee('Accept pledge increase');

        $query = ['harvest_id' => $this->harvest->id, 'member_id' => $this->member->id];
        $this->getJson(route('finance.harvest-pledges', $query))->assertJsonPath('pledges.0.current', 0);
        $this->getJson(route('finance.harvest-pledges', $query + ['transaction_id' => $tx->id]))->assertJsonPath('pledges.0.current', 2000);
    }
}
