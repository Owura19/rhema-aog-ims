<?php

namespace Tests\Feature\Finance;

use App\Contracts\SmsSender;
use App\Models\Account;
use App\Models\Harvest;
use App\Models\JournalEntry;
use App\Models\Member;
use App\Models\Pledge;
use App\Models\PledgePayment;
use App\Models\PledgePurpose;
use App\Models\SmsLog;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * How a single payment behaves today. Written and run against the code as it was BEFORE
 * "several payments on one receipt" was built, so that build can be shown to change none of it.
 */
class SinglePaymentPinningTest extends TestCase
{
    use RefreshDatabase;

    private const TODAY = '2026-11-30';

    private User $admin;
    private Member $ama;
    private Member $kofi;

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
        $this->account('1200', 'Bank', 'Asset', false, $group->id);
        $this->account('4200', 'Tithe', 'Income');
        $this->account('4300', 'Harvest', 'Income');

        $this->ama = Member::create(['first_name' => 'Ama', 'last_name' => 'Mensah', 'phone' => '0241234567']);
        $this->kofi = Member::create(['first_name' => 'Kofi', 'last_name' => 'Owusu', 'phone' => '0207654321']);
    }

    private function account(string $code, string $name, string $type, bool $group = false, ?int $parent = null): Account
    {
        return $this->a[$code] = Account::create(['code' => $code, 'name' => $name, 'type' => $type, 'parent_id' => $parent,
            'is_group' => $group, 'is_active' => true, 'sort_order' => (int) $code]);
    }

    private function submit(array $more = []): TestResponse
    {
        return $this->actingAs($this->admin)->post(route('finance.store'), $more + [
            'type' => 'Tithe', 'category' => 'Income', 'account_id' => $this->a['4200']->id, 'cash_account_id' => $this->a['1100']->id,
            'amount' => '500.00', 'member_id' => $this->ama->id, 'transaction_date' => self::TODAY, 'payment_method' => 'Cash', 'status' => 'Confirmed',
        ]);
    }

    private function record(array $more = []): Transaction
    {
        $this->submit($more)->assertSessionHasNoErrors()->assertRedirect();

        return Transaction::latest('id')->firstOrFail();
    }

    private function harvestMoney(array $more = []): array
    {
        return $more + ['type' => 'Harvest', 'account_id' => $this->a['4300']->id, 'amount' => '200.00', 'harvest_id' => $this->harvest()->id];
    }

    private function harvest(): Harvest
    {
        return Harvest::firstOrCreate(['name' => 'Harvest 2026'], ['year' => 2026, 'target_amount' => 1000, 'status' => 'Active']);
    }

    private function pledge(): Pledge
    {
        return Pledge::create([
            'member_id' => $this->ama->id, 'pledge_purpose_id' => PledgePurpose::firstOrCreate(['name' => 'Harvest'])->id,
            'harvest_id' => $this->harvest()->id, 'amount_pledged' => 500, 'date_pledged' => '2026-11-01', 'status' => 'Active',
        ]);
    }

    /** @return list<array{0: string, 1: float, 2: float}> [account code, debit, credit] of the transaction's one entry */
    private function ledger(Transaction $transaction): array
    {
        $entry = JournalEntry::with('lines.account')->where('source_type', 'transaction')->where('source_id', $transaction->id)->sole();

        return $entry->lines->map(fn ($l) => [$l->account->code, (float) $l->debit, (float) $l->credit])
            ->sortBy(fn ($l) => $l[0])->values()->all();
    }

    private function edit(Transaction $transaction, array $changes): TestResponse
    {
        $t = $transaction->fresh();

        return $this->actingAs($this->admin)->put(route('finance.update', $t), $changes + [
            'type' => $t->type, 'category' => $t->category, 'amount' => (string) $t->amount, 'member_id' => $t->member_id, 'payer_name' => $t->payer_name,
            'transaction_date' => $t->transaction_date->toDateString(), 'payment_method' => $t->payment_method, 'status' => $t->status,
            'description' => $t->description,
        ]);
    }

    /** @return list<string> */
    private function sent(): array
    {
        return array_column($this->app->make(SmsSender::class)->messages, 'message');
    }

    public function test_a_tithe_is_one_transaction_one_entry_and_one_text(): void
    {
        $t = $this->record();

        $this->assertSame(1, Transaction::count());
        $this->assertNull($t->receipt_number);
        $this->assertSame(['Tithe', 'Income', '500.00', 'Confirmed', 'Cash', $this->ama->id, $this->admin->id],
            [$t->type, $t->category, $t->amount, $t->status, $t->payment_method, $t->member_id, $t->recorded_by]);
        $this->assertMatchesRegularExpression('/^TXN-\d{5}$/', $t->reference);
        $this->assertSame([['1100', 500.0, 0.0], ['4200', 0.0, 500.0]], $this->ledger($t));
        $this->assertSame(["Dear Ama, we received your tithe of GHS 500.00 on 30 Nov 2026. Ref {$t->reference}. God bless you. - Rhema AoG"], $this->sent());
        $this->assertSame("receipt:txn:{$t->id}:{$this->ama->id}", SmsLog::sole()->dedupe_key);
    }

    public function test_an_old_tithe_is_not_texted(): void
    {
        $this->record(['transaction_date' => '2026-11-22']);

        $this->assertSame([], $this->sent());
    }

    public function test_harvest_money_goes_on_the_members_pledge(): void
    {
        $pledge = $this->pledge();
        $t = $this->record($this->harvestMoney());

        $payment = PledgePayment::sole();
        $this->assertSame([$pledge->id, $t->id, '200.00'], [$payment->pledge_id, $payment->transaction_id, $payment->amount]);
        $this->assertSame(300.0, (float) $pledge->fresh()->balance);
        $this->assertSame([['1100', 200.0, 0.0], ['4300', 0.0, 200.0]], $this->ledger($t));
        $this->assertSame(['Thank you Ama: GHS 200.00 for Harvest 2026, 30 Nov 2026. Paid 200.00 of 500.00, bal 300.00. Rhema AoG'], $this->sent());
    }

    public function test_more_than_the_balance_is_refused_without_the_tick(): void
    {
        $this->pledge();

        $this->submit($this->harvestMoney(['amount' => '650.00']))->assertSessionHasErrors('accept_increase');

        $this->assertSame([0, 0, 0], [Transaction::count(), PledgePayment::count(), JournalEntry::count()]);
    }

    public function test_more_than_the_balance_raises_the_pledge_with_the_tick(): void
    {
        $pledge = $this->pledge();

        $this->record($this->harvestMoney(['amount' => '650.00', 'accept_increase' => '1']));

        $this->assertSame(650.0, (float) $pledge->fresh()->amount_pledged);
        $this->assertSame(150.0, (float) PledgePayment::sole()->pledge_increase);
    }

    public function test_a_member_with_no_pledge_is_recorded_as_a_harvest_giver(): void
    {
        $t = $this->record($this->harvestMoney());

        $pledge = Pledge::sole();
        $this->assertTrue($pledge->isGiver());
        $this->assertSame([$this->ama->id, 200.0], [$pledge->member_id, (float) $pledge->amount_pledged]);
        $this->assertSame($t->id, PledgePayment::sole()->transaction_id);
    }

    public function test_the_member_date_method_and_paid_into_account_can_be_edited(): void
    {
        $t = $this->record();

        $this->edit($t, [
            'member_id' => $this->kofi->id, 'transaction_date' => '2026-11-28', 'payment_method' => 'Bank Transfer', 'cash_account_id' => $this->a['1200']->id,
        ])->assertSessionHasNoErrors()->assertRedirect(route('finance.show', $t));

        $t->refresh();
        $this->assertSame([$this->kofi->id, '2026-11-28', 'Bank Transfer'], [$t->member_id, $t->transaction_date->toDateString(), $t->payment_method]);
        $this->assertSame([['1200', 500.0, 0.0], ['4200', 0.0, 500.0]], $this->ledger($t));
    }

    public function test_the_payer_name_and_status_can_be_edited(): void
    {
        $t = $this->record(['member_id' => null, 'payer_name' => 'Yaw Boateng']);

        $this->edit($t, ['payer_name' => 'Yaw Boakye', 'status' => 'Pending', 'cash_account_id' => $this->a['1100']->id])
            ->assertSessionHasNoErrors();

        $this->assertSame(['Yaw Boakye', 'Pending'], [$t->fresh()->payer_name, $t->fresh()->status]);
        $this->assertSame(0, JournalEntry::where('source_type', 'transaction')->count());
    }

    public function test_editing_the_amount_reposts_and_texts_a_correction(): void
    {
        $t = $this->record();

        $this->edit($t, ['amount' => '450.00'])->assertSessionHasNoErrors();

        $this->assertSame([['1100', 450.0, 0.0], ['4200', 0.0, 450.0]], $this->ledger($t));
        $this->assertSame("Dear Ama, payment {$t->reference} of GHS 500.00 on 30 Nov 2026 was changed to GHS 450.00. Questions? Contact the church. - Rhema AoG",
            $this->sent()[1]);
    }

    public function test_voiding_removes_the_entry_and_the_pledge_payment_and_texts(): void
    {
        $pledge = $this->pledge();
        $t = $this->record($this->harvestMoney());

        $this->actingAs($this->admin)->delete(route('finance.destroy', $t))->assertRedirect(route('finance.index'));

        $this->assertSoftDeleted($t);
        $this->assertSame([0, 0], [JournalEntry::count(), PledgePayment::count()]);
        $this->assertSame(500.0, (float) $pledge->fresh()->balance);
        $this->assertSame("Dear Ama, payment {$t->reference} of GHS 200.00 on 30 Nov 2026 was cancelled. Questions? Contact the church. - Rhema AoG",
            $this->sent()[1]);
    }

    public function test_the_printed_receipt_shows_the_transaction_and_its_pledge(): void
    {
        $pledge = $this->pledge();
        $t = $this->record($this->harvestMoney());

        $this->actingAs($this->admin)->get(route('finance.receipt.print', $t))->assertOk()
            ->assertSee($t->reference)->assertSee('200.00')->assertSee($pledge->reference)->assertSee('300.00')
            ->assertDontSee('RCT-');
    }

    public function test_the_list_finds_a_payment_by_its_reference(): void
    {
        $first = $this->record();
        $second = $this->record(['amount' => '75.00']);

        $response = $this->actingAs($this->admin)->get(route('finance.index', ['search' => $second->reference]))->assertOk();

        $this->assertSame([$second->id], $response->viewData('transactions')->pluck('id')->all());
    }

    public function test_the_pledge_page_still_changes_the_date_and_method_of_a_linked_payment(): void
    {
        $pledge = $this->pledge();
        $t = $this->record($this->harvestMoney());
        $payment = PledgePayment::sole();

        $this->actingAs($this->admin)->patch(route('pledges.payments.update', [$pledge, $payment]), [
            'amount' => '200.00', 'payment_date' => '2026-11-27', 'payment_method' => 'Mobile Money',
        ])->assertSessionHasNoErrors();

        $this->assertSame(['2026-11-27', 'Mobile Money'], [$t->fresh()->transaction_date->toDateString(), $t->fresh()->payment_method]);
    }
}
