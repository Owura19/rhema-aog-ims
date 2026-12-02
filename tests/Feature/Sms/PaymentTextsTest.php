<?php

namespace Tests\Feature\Sms;

use App\Contracts\SmsSender;
use App\Jobs\SendSmsJob;
use App\Models\Account;
use App\Models\Harvest;
use App\Models\Member;
use App\Models\PaymentVoucher;
use App\Models\Pledge;
use App\Models\PledgePayment;
use App\Models\PledgePurpose;
use App\Models\SmsLog;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Sms\FakeSmsSender;
use App\Services\Sms\PaymentTexts;
use App\Services\Sms\SmsResult;
use App\Services\Sms\SmsService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/** Receipts and corrections for money recorded in Finance and on pledge pages. Today is 30 November 2026. */
class PaymentTextsTest extends TestCase
{
    use RefreshDatabase;

    private const TODAY = '2026-11-30';
    private const NUMBER = '+233241234567';

    private User $admin;
    private Member $ama;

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
        $this->account('1410', 'Computers', 'Asset');
        foreach (['4101' => 'Offering', '4200' => 'Tithe', '4300' => 'Harvest', '4500' => 'Project Offering', '4700' => 'Other Income', '4412' => 'Donation Received', '4712' => 'Seed Sowing'] as $code => $name) {
            $this->account((string) $code, $name, 'Income');
        }
        $this->account('5201', 'General Expense', 'Expense');

        $this->ama = $this->member('Ama', '0241234567');
    }

    private function account(string $code, string $name, string $type, bool $group = false, ?int $parent = null): Account
    {
        return $this->a[$code] = Account::create(['code' => $code, 'name' => $name, 'type' => $type, 'parent_id' => $parent,
            'is_group' => $group, 'is_active' => true, 'sort_order' => (int) $code]);
    }

    private function member(string $first, ?string $phone, array $more = []): Member
    {
        return Member::create(['first_name' => $first, 'last_name' => 'Mensah', 'phone' => $phone] + $more);
    }

    private function sms(): FakeSmsSender
    {
        return $this->app->make(SmsSender::class);
    }

    /** @return list<string> every text handed to the provider, in order */
    private function sent(): array
    {
        return array_column($this->sms()->messages, 'message');
    }

    private function day(int $daysAgo): string
    {
        return today()->subDays($daysAgo)->toDateString();
    }

    private function form(array $more = []): array
    {
        return $more + [
            'type' => 'Tithe', 'category' => 'Income', 'account_id' => $this->a['4200']->id, 'cash_account_id' => $this->a['1100']->id,
            'amount' => '100.00', 'member_id' => $this->ama->id, 'transaction_date' => self::TODAY, 'payment_method' => 'Cash', 'status' => 'Confirmed',
        ];
    }

    private function record(array $more = []): Transaction
    {
        $this->actingAs($this->admin)->post(route('finance.store'), $this->form($more))->assertSessionHasNoErrors()->assertRedirect();

        return Transaction::latest('id')->firstOrFail();
    }

    /** Saves the Finance edit form as prefilled, with the given changes. */
    private function edit(Transaction $transaction, array $changes): TestResponse
    {
        $t = $transaction->fresh();
        $payment = PledgePayment::with('pledge')->where('transaction_id', $t->id)->first();
        $harvest = $t->type === 'Harvest' && $payment ? ['harvest_id' => $payment->pledge->harvest_id, 'pledge_id' => (string) $payment->pledge_id] : [];

        return $this->actingAs($this->admin)->put(route('finance.update', $t), $changes + $harvest + [
            'type' => $t->type, 'category' => $t->category, 'amount' => (string) $t->amount, 'member_id' => $t->member_id, 'payer_name' => $t->payer_name,
            'transaction_date' => $t->transaction_date->toDateString(), 'payment_method' => $t->payment_method, 'status' => $t->status,
            'cash_account_id' => $this->a['1100']->id, 'description' => $t->description,
        ])->assertSessionHasNoErrors()->assertRedirect(route('finance.show', $t));
    }

    private function remove(Transaction $transaction): void
    {
        $this->actingAs($this->admin)->delete(route('finance.destroy', $transaction))->assertRedirect(route('finance.index'));
    }

    private function harvest(string $name = 'Harvest 2026'): Harvest
    {
        return Harvest::create(['name' => $name, 'year' => 2026, 'target_amount' => 1000, 'status' => 'Active']);
    }

    private function pledge(string $purpose = 'Building Project', ?Harvest $harvest = null, ?Member $member = null, array $more = []): Pledge
    {
        return Pledge::create($more + [
            'member_id' => ($member ?? $this->ama)->id, 'pledge_purpose_id' => PledgePurpose::firstOrCreate(['name' => $harvest ? 'Harvest' : $purpose])->id,
            'harvest_id' => $harvest?->id, 'amount_pledged' => 500, 'date_pledged' => '2026-11-01', 'status' => 'Active',
        ]);
    }

    private function pay(Pledge $pledge, string $amount = '200.00', string $date = self::TODAY): PledgePayment
    {
        $this->actingAs($this->admin)->post(route('pledges.payments.store', $pledge), ['amount' => $amount, 'payment_date' => $date, 'payment_method' => 'Cash'])
            ->assertSessionHasNoErrors()->assertRedirect(route('pledges.show', $pledge));

        return PledgePayment::latest('id')->firstOrFail();
    }

    private function editPayment(PledgePayment $payment, array $changes): void
    {
        $p = $payment->fresh();
        $this->actingAs($this->admin)->patch(route('pledges.payments.update', [$p->pledge_id, $p]), $changes + [
            'amount' => (string) $p->amount, 'payment_date' => $p->payment_date->toDateString(), 'payment_method' => $p->payment_method, 'notes' => $p->notes,
        ])->assertSessionHasNoErrors()->assertRedirect(route('pledges.show', $p->pledge_id));
    }

    private function removePayment(PledgePayment $payment): void
    {
        $this->actingAs($this->admin)->delete(route('pledges.payments.destroy', [$payment->pledge_id, $payment]))->assertRedirect();
    }

    private function correction(Transaction $t, string $old, string $change, string $date = '30 Nov 2026'): string
    {
        return "Dear Ama, payment {$t->reference} of GHS {$old} on {$date} {$change}. Questions? Contact the church. - Rhema AoG";
    }

    // ── which payments are texted ─────────────────────────────

    public static function texted(): array
    {
        return [
            'tithe'            => ['Tithe', '4200', 'tithe', 'Dear Ama, we received your tithe of GHS 100.00 on 30 Nov 2026. Ref %s. God bless you. - Rhema AoG'],
            'offering'         => ['Offering', '4101', 'offering', 'Dear Ama, we received your offering of GHS 100.00 on 30 Nov 2026. Ref %s. God bless you. - Rhema AoG'],
            'project offering' => ['Project Offering', '4500', 'pledge_payment', 'Dear Ama, we received GHS 100.00 for Project Offering on 30 Nov 2026. Ref %s. God bless you. - Rhema AoG'],
        ];
    }

    #[DataProvider('texted')]
    public function test_recording_in_finance_sends_a_receipt(string $type, string $code, string $template, string $text): void
    {
        $t = $this->record(['type' => $type, 'account_id' => $this->a[$code]->id]);

        $this->assertSame([sprintf($text, $t->reference)], $this->sent());
        $this->assertSame(self::NUMBER, $this->sms()->messages[0]['to']);
        $log = SmsLog::sole();
        $this->assertSame([$template, "receipt:txn:{$t->id}:{$this->ama->id}", SmsLog::SENT, 1], [$log->type, $log->dedupe_key, $log->status, $log->segments]);
        $this->assertTrue($log->related->is($t));
    }

    public function test_harvest_money_on_a_pledge_shows_paid_pledged_and_balance(): void
    {
        $harvest = $this->harvest();
        $pledge = $this->pledge(harvest: $harvest);

        $this->record(['type' => 'Harvest', 'account_id' => $this->a['4300']->id, 'harvest_id' => $harvest->id, 'pledge_id' => $pledge->id]);

        $this->assertSame(['Thank you Ama: GHS 100.00 for Harvest 2026, 30 Nov 2026. Paid 100.00 of 500.00, bal 400.00. Rhema AoG'], $this->sent());
        $this->assertSame('harvest', SmsLog::sole()->type);
    }

    public function test_harvest_money_from_a_giver_has_no_paid_or_balance(): void
    {
        $t = $this->record(['type' => 'Harvest', 'account_id' => $this->a['4300']->id, 'harvest_id' => $this->harvest()->id]);

        $this->assertSame(["Dear Ama, we received GHS 100.00 for Harvest 2026 on 30 Nov 2026. Ref {$t->reference}. God bless you. - Rhema AoG"], $this->sent());
        $this->assertTrue(Pledge::sole()->isGiver());

        // The same from the pledge page, on the giver's own pledge.
        $payment = $this->pay(Pledge::sole(), '20.00');
        $this->assertSame("Dear Ama, we received GHS 20.00 for Harvest 2026 on 30 Nov 2026. Ref {$payment->transaction->reference}. God bless you. - Rhema AoG", $this->sent()[1]);
    }

    public function test_a_payment_on_a_pledge_page_sends_a_receipt(): void
    {
        $payment = $this->pay($this->pledge('Building Project'));

        $t = $payment->transaction;
        $this->assertSame(["Dear Ama, we received GHS 200.00 for Building Project on 30 Nov 2026. Ref {$t->reference}. God bless you. - Rhema AoG"], $this->sent());
        $this->assertSame("receipt:txn:{$t->id}:{$this->ama->id}", SmsLog::sole()->dedupe_key);
    }

    public function test_a_harvest_payment_on_a_pledge_page_uses_the_harvest_wording(): void
    {
        $this->pay($this->pledge(harvest: $this->harvest()));

        $this->assertSame(['Thank you Ama: GHS 200.00 for Harvest 2026, 30 Nov 2026. Paid 200.00 of 500.00, bal 300.00. Rhema AoG'], $this->sent());
    }

    public static function silent(): array
    {
        return [
            'seed'                    => [['type' => 'Seed', 'account_code' => '4712']],
            'donation'                => [['type' => 'Donation', 'account_code' => '4412']],
            'other'                   => [['type' => 'Other', 'account_code' => '4700']],
            'a typed pledge'          => [['type' => 'Pledge']],
            'expense type'            => [['type' => 'Expense', 'category' => 'Expense', 'account_code' => '5201']],
            'tithe paid out'          => [['category' => 'Expense']],
            'pending'                 => [['status' => 'Pending']],
            'cancelled'               => [['status' => 'Cancelled']],
            'an asset movement'       => [['category' => 'Asset', 'direction' => 'in', 'account_code' => '1410']],
            'no member'               => [['member_id' => null]],
            'only a payer name'       => [['member_id' => null, 'payer_name' => 'Ama Mensah']],
        ];
    }

    #[DataProvider('silent')]
    public function test_other_payments_stay_silent_with_no_log_row(array $more): void
    {
        if (isset($more['account_code'])) {
            $more['account_id'] = $this->a[$more['account_code']]->id;
            unset($more['account_code']);
        }

        $t = $this->record($more);
        $this->edit($t, ['amount' => '150.00']);
        $this->remove($t);

        $this->assertSame(0, SmsLog::count());
        $this->assertSame([], $this->sent());
    }

    public function test_a_deleted_member_is_not_texted_and_no_row_is_written(): void
    {
        $pledge = $this->pledge();
        $this->ama->delete();

        $this->pay($pledge);

        $this->assertSame(0, SmsLog::count());
    }

    public function test_a_pledge_with_no_member_is_silent(): void
    {
        $this->pay($this->pledge(more: ['member_id' => null, 'pledger_name' => 'Example Traders']));

        $this->assertSame(0, SmsLog::count());
    }

    public static function skipped(): array
    {
        return [
            'opted out'  => [['sms_opt_out' => true], '0241234567', 'opted out'],
            'no phone'   => [[], null, 'no valid phone number'],
            'fixed line' => [[], '0302123456', 'fixed line only'],
            'shared'     => [[], '0241234567', 'shared number'],
        ];
    }

    #[DataProvider('skipped')]
    public function test_members_who_cannot_be_texted_are_recorded_as_skipped(array $more, ?string $phone, string $reason): void
    {
        if ($reason === 'shared number') {
            config(['sms.skip_shared_numbers' => true]);   // Ama already has this number
        }
        $kofi = $this->member('Kofi', $phone, $more);

        $t = $this->record(['member_id' => $kofi->id]);

        $log = SmsLog::sole();
        $this->assertSame([SmsLog::SKIPPED, $reason], [$log->status, $log->skip_reason]);
        $this->assertSame([], $this->sent());
        // No correction follows a receipt that was never sent.
        $this->edit($t, ['amount' => '120.00']);
        $this->remove($t);
        $this->assertSame(1, SmsLog::count());
    }

    // ── the 7-day rule ────────────────────────────────────────

    public static function dates(): array
    {
        return ['today' => [0, true], 'seven days ago' => [7, true], 'eight days ago' => [8, false], 'tomorrow' => [-1, false]];
    }

    #[DataProvider('dates')]
    public function test_only_a_payment_of_the_last_seven_days_is_texted(int $daysAgo, bool $texted): void
    {
        $this->record(['transaction_date' => $this->day($daysAgo)]);
        $this->pay($this->pledge(), date: $this->day($daysAgo));

        $this->assertSame($texted ? 2 : 0, SmsLog::count());
        $this->assertCount($texted ? 2 : 0, $this->sent());
    }

    public static function laterDays(): array
    {
        return ['on the seventh day' => [7, true], 'on the eighth day' => [8, false]];
    }

    #[DataProvider('laterDays')]
    public function test_corrections_follow_the_same_seven_days(int $daysLater, bool $texted): void
    {
        $changed = $this->record();
        $deleted = $this->record();
        $paid = $this->pay($this->pledge());
        $dropped = $this->pay($this->pledge('Roof'));
        $this->assertCount(4, $this->sent());
        Carbon::setTestNow(today()->addDays($daysLater)->setTime(9, 0));

        $this->edit($changed, ['amount' => '150.00']);
        $this->remove($deleted);
        $this->editPayment($paid, ['amount' => '250.00']);
        $this->removePayment($dropped);

        $this->assertCount($texted ? 8 : 4, $this->sent());
        $this->assertSame($texted ? 8 : 4, SmsLog::count());
    }

    public function test_an_old_payment_edited_without_a_receipt_texts_nobody(): void
    {
        $t = $this->record(['transaction_date' => $this->day(30)]);

        $this->edit($t, ['amount' => '150.00', 'transaction_date' => self::TODAY]);   // now recent, but never receipted
        $this->remove($t);

        $this->assertSame(0, SmsLog::count());
    }

    // ── when edits send a text ────────────────────────────────

    public function test_pending_becoming_confirmed_sends_the_first_receipt(): void
    {
        $t = $this->record(['status' => 'Pending']);

        $this->edit($t, ['status' => 'Confirmed']);

        $this->assertSame(["Dear Ama, we received your tithe of GHS 100.00 on 30 Nov 2026. Ref {$t->reference}. God bless you. - Rhema AoG"], $this->sent());
    }

    public function test_a_changed_amount_sends_a_correction(): void
    {
        $t = $this->record();

        $this->edit($t, ['amount' => '150.00']);
        $this->edit($t, ['amount' => '175.50']);

        $this->assertSame([
            $this->correction($t, '100.00', 'was changed to GHS 150.00'),
            $this->correction($t, '150.00', 'was changed to GHS 175.50'),
        ], array_slice($this->sent(), 1));
        $this->assertSame(["correction:txn:{$t->id}:1", "correction:txn:{$t->id}:2"], SmsLog::where('type', 'correction')->orderBy('id')->pluck('dedupe_key')->all());
    }

    public static function takenBack(): array
    {
        return [
            'cancelled'      => [['status' => 'Cancelled']],
            'set to pending' => [['status' => 'Pending']],
            'reclassified'   => [['type' => 'Donation']],
            'now paid out'   => [['category' => 'Expense']],
            'member removed' => [['member_id' => null]],
            'deleted'        => [null],
        ];
    }

    #[DataProvider('takenBack')]
    public function test_a_payment_that_stops_counting_sends_was_cancelled(?array $change): void
    {
        $t = $this->record();

        $change === null ? $this->remove($t) : $this->edit($t, $change);

        $this->assertSame([$this->correction($t, '100.00', 'was cancelled')], array_slice($this->sent(), 1));
    }

    public function test_cancelled_then_confirmed_again_sends_was_restored(): void
    {
        $t = $this->record();
        $this->edit($t, ['status' => 'Cancelled']);

        $this->edit($t, ['status' => 'Confirmed', 'amount' => '90.00']);

        $this->assertSame($this->correction($t, '100.00', 'was restored at GHS 90.00'), $this->sent()[2]);
        $this->assertCount(3, $this->sent());
        $this->assertSame(1, SmsLog::where('dedupe_key', 'like', 'receipt:%')->count());
    }

    public function test_a_changed_member_cancels_for_one_and_receipts_the_other(): void
    {
        $kofi = $this->member('Kofi', '0207654321');
        $t = $this->record();

        $this->edit($t, ['member_id' => $kofi->id]);

        $this->assertSame($this->correction($t, '100.00', 'was cancelled'), $this->sms()->lastMessageTo(self::NUMBER));
        $this->assertSame(
            ["Dear Kofi, we received your tithe of GHS 100.00 on 30 Nov 2026. Ref {$t->reference}. God bless you. - Rhema AoG"],
            $this->sms()->messagesTo('+233207654321'),
        );

        // ...and moved back: Ama is told it is restored, Kofi that it is cancelled.
        $this->edit($t, ['member_id' => $this->ama->id]);
        $this->assertSame($this->correction($t, '100.00', 'was restored at GHS 100.00'), $this->sms()->lastMessageTo(self::NUMBER));
        $this->assertStringContainsString('was cancelled', $this->sms()->lastMessageTo('+233207654321'));
        $this->assertCount(5, $this->sent());
    }

    public static function quietChanges(): array
    {
        return [
            'date'      => [['transaction_date' => '2026-11-28']],
            'method'    => [['payment_method' => 'Mobile Money']],
            'note'      => [['description' => 'A note']],
            'type kept counting' => [['type' => 'Offering']],
            'nothing'   => [[]],
        ];
    }

    #[DataProvider('quietChanges')]
    public function test_date_method_or_note_changes_send_nothing(array $change): void
    {
        $t = $this->record();

        $this->edit($t, $change);

        $this->assertCount(1, $this->sent());
        $this->assertSame(1, SmsLog::count());
    }

    public function test_moving_harvest_money_to_another_pledge_or_campaign_sends_nothing(): void
    {
        $harvest = $this->harvest();
        $first = $this->pledge(harvest: $harvest);
        $second = $this->pledge(harvest: $harvest);
        $other = $this->pledge(harvest: $this->harvest('Thanksgiving'));
        $t = $this->record(['type' => 'Harvest', 'account_id' => $this->a['4300']->id, 'harvest_id' => $harvest->id, 'pledge_id' => $first->id]);

        $this->edit($t, ['pledge_id' => (string) $second->id]);
        $this->edit($t, ['harvest_id' => $other->harvest_id, 'pledge_id' => (string) $other->id]);

        $this->assertSame($other->id, PledgePayment::sole()->pledge_id);
        $this->assertCount(1, $this->sent());
    }

    public function test_pledge_page_edits_and_deletes_send_corrections(): void
    {
        $payment = $this->pay($this->pledge());
        $t = $payment->transaction;

        $this->editPayment($payment, ['payment_date' => $this->day(1), 'payment_method' => 'Cheque', 'notes' => 'A note']);
        $this->assertCount(1, $this->sent());

        $this->editPayment($payment, ['amount' => '250.00']);
        $this->removePayment($payment);

        $this->assertSame([
            $this->correction($t, '200.00', 'was changed to GHS 250.00', '29 Nov 2026'),
            $this->correction($t, '250.00', 'was cancelled', '29 Nov 2026'),
        ], array_slice($this->sent(), 1));
    }

    public function test_finance_edits_and_deletes_of_a_pledge_payment_send_corrections(): void
    {
        $payment = $this->pay($this->pledge());
        $t = $payment->transaction;

        $this->edit($t, ['description' => 'Only the note']);
        $this->edit($t, ['amount' => '220.00']);
        $this->remove($t);

        $this->assertSame([
            $this->correction($t, '200.00', 'was changed to GHS 220.00'),
            $this->correction($t, '220.00', 'was cancelled'),
        ], array_slice($this->sent(), 1));
    }

    public function test_a_finance_change_to_a_harvest_payment_made_on_the_pledge_page_is_corrected(): void
    {
        $harvest = $this->harvest();
        $t = $this->record(['type' => 'Harvest', 'account_id' => $this->a['4300']->id, 'harvest_id' => $harvest->id, 'pledge_id' => $this->pledge(harvest: $harvest)->id]);

        $this->editPayment(PledgePayment::sole(), ['amount' => '120.00']);

        $this->assertSame($this->correction($t, '100.00', 'was changed to GHS 120.00'), $this->sent()[1]);
    }

    public function test_payments_with_no_finance_record_stay_silent(): void
    {
        $pledge = $this->pledge();
        $imported = PledgePayment::withoutEvents(fn () => PledgePayment::create(['pledge_id' => $pledge->id, 'amount' => 50, 'payment_date' => self::TODAY, 'payment_method' => 'Cash']));

        $this->editPayment($imported, ['amount' => '60.00']);
        $this->removePayment($imported);

        $this->assertSame(0, SmsLog::count());
    }

    // ── what the receipt's state allows ───────────────────────

    public static function receiptStates(): array
    {
        return ['sent' => [SmsLog::SENT, true], 'unknown' => [SmsLog::UNKNOWN, true], 'failed' => [SmsLog::FAILED, false], 'skipped' => [SmsLog::SKIPPED, false]];
    }

    #[DataProvider('receiptStates')]
    public function test_a_correction_goes_only_where_the_receipt_may_have_arrived(string $status, bool $corrected): void
    {
        $t = $this->record();
        SmsLog::query()->update(['status' => $status]);

        $this->edit($t, ['amount' => '150.00']);
        $this->remove($t);

        $this->assertSame($corrected ? 3 : 1, SmsLog::count());
    }

    public function test_an_unclear_send_is_corrected(): void
    {
        $this->sms()->results = [SmsResult::unknown('no answer')];
        $t = $this->record();
        $this->assertSame(SmsLog::UNKNOWN, SmsLog::sole()->status);

        $this->remove($t);

        $this->assertCount(2, $this->sent());
    }

    public function test_a_waiting_receipt_is_corrected_in_place(): void
    {
        Queue::fake();
        $t = $this->record();

        $this->edit($t, ['amount' => '150.00']);

        $log = SmsLog::sole();
        $this->assertSame([SmsLog::QUEUED, "receipt:txn:{$t->id}:{$this->ama->id}"], [$log->status, $log->dedupe_key]);
        $this->assertStringContainsString('your tithe of GHS 150.00', $log->message);
        Queue::assertPushed(SendSmsJob::class, 1);
        (new SendSmsJob($log->id))->handle($this->sms());   // the worker, later
        $this->assertSame([$log->message], $this->sent());
    }

    public function test_a_waiting_receipt_is_withdrawn_when_cancelled_and_sent_if_restored(): void
    {
        Queue::fake();
        $t = $this->record();

        $this->edit($t, ['status' => 'Cancelled']);

        $log = SmsLog::sole();
        $this->assertSame([SmsLog::SKIPPED, PaymentTexts::WITHDRAWN], [$log->status, $log->skip_reason]);
        (new SendSmsJob($log->id))->handle($this->sms());
        $this->assertSame([], $this->sent());

        $this->edit($t, ['status' => 'Confirmed', 'amount' => '80.00']);

        $log->refresh();
        $this->assertSame([SmsLog::QUEUED, null, 1], [$log->status, $log->skip_reason, SmsLog::count()]);
        $this->assertStringContainsString('we received your tithe of GHS 80.00', $log->message);
        Queue::assertPushed(SendSmsJob::class, 2);
    }

    public function test_a_waiting_receipt_is_held_back_even_when_the_payment_is_old_by_then(): void
    {
        Queue::fake();
        $changed = $this->record();
        $deleted = $this->record();
        Carbon::setTestNow(today()->addDays(9));

        $this->edit($changed, ['amount' => '150.00']);
        $this->remove($deleted);

        $this->assertSame(2, SmsLog::where('status', SmsLog::SKIPPED)->where('skip_reason', PaymentTexts::WITHDRAWN)->count());
        $this->assertSame(2, SmsLog::count());
    }

    // ── once only ─────────────────────────────────────────────

    public function test_the_same_action_twice_texts_once(): void
    {
        $t = $this->record();
        app(PaymentTexts::class)->received($t);
        app(PaymentTexts::class)->received($t->fresh());
        $this->assertCount(1, $this->sent());

        $this->edit($t, ['amount' => '150.00']);
        $this->edit($t, ['amount' => '150.00']);
        $this->assertCount(2, $this->sent());

        $this->remove($t);
        $this->actingAs($this->admin)->delete(route('finance.destroy', $t->id))->assertNotFound();
        $this->assertCount(3, $this->sent());
    }

    // ── failures and wording ──────────────────────────────────

    public function test_a_failure_in_the_texts_never_stops_a_payment(): void
    {
        $receipted = $this->record();
        $this->app->bind(SmsService::class, fn () => throw new RuntimeException('Texting is broken for Ama 0241234567'));
        Log::spy();

        $t = $this->record(['amount' => '70.00']);
        $this->assertSame('70.00', $t->amount);
        $this->edit($receipted, ['amount' => '110.00']);
        $this->assertSame('110.00', $receipted->fresh()->amount);
        $payment = $this->pay($this->pledge());
        $this->editPayment(PledgePayment::findOrFail($payment->id), ['amount' => '210.00']);
        $this->assertSame('210.00', $payment->fresh()->amount);
        $this->remove($receipted);
        $this->assertSoftDeleted($receipted);

        $this->actingAs($this->admin)->post(route('finance.store'), $this->form())->assertSessionHas('success', fn (string $s) => str_contains($s, 'recorded successfully'));
        Log::shouldHaveReceived('error')->atLeast()->times(4)->withArgs(function (string $message, array $context) {
            $this->assertSame('Payment text not handled', $message);
            $this->assertSame(['transaction_id', 'exception', 'at'], array_keys($context));
            $this->assertStringNotContainsString('Ama', json_encode($context));

            return true;
        });
    }

    public function test_a_broken_template_is_logged_and_the_payment_kept(): void
    {
        config(['sms_templates.tithe.text' => 'Dear {name}, {missing}']);
        Log::spy();

        $t = $this->record();

        $this->assertSame(1, Transaction::count());
        $this->assertSame(0, SmsLog::count());
        Log::shouldHaveReceived('error')->once();
    }

    public function test_long_names_are_shortened_in_the_text_only(): void
    {
        $long = 'Rhema Assembly Church Building and Mission House Project';
        $harvest = $this->harvest($long);
        $member = $this->member(str_repeat('N', 25), '0207654321');
        $big = ['amount_pledged' => 250000];

        $this->pay($this->pledge(harvest: $harvest, member: $member, more: $big), '250000.00');
        $this->pay($this->pledge($long, member: $member, more: $big), '250000.00');
        $this->record(['type' => 'Harvest', 'account_id' => $this->a['4300']->id, 'harvest_id' => $harvest->id, 'member_id' => $this->member('Esi', '0551234567')->id, 'amount' => '250000']);

        $short = 'Rhema Assembly Church Building...';
        $this->assertSame(33, strlen($short));
        foreach (SmsLog::orderBy('id')->get() as $log) {
            $this->assertStringContainsString($short, $log->message);
            $this->assertStringNotContainsString('Mission', $log->message);
            $this->assertSame(1, $log->segments, $log->message);
            $this->assertLessThanOrEqual(160, strlen($log->message));
        }
        $this->assertSame($long, $harvest->fresh()->name);
        $this->assertSame(1, PledgePurpose::where('name', $long)->count());
    }

    public function test_a_name_of_33_characters_is_left_whole(): void
    {
        $name = str_repeat('P', 33);
        $this->pay($this->pledge($name));

        $this->assertStringContainsString($name . ' on', $this->sent()[0]);
    }

    // ── what stays silent ─────────────────────────────────────

    public function test_day_born_offerings_stay_silent(): void
    {
        $this->actingAs($this->admin)->post(route('day-born.store'), ['service_date' => '2026-11-29', 'amounts' => [0 => '120', 1 => '80', 2 => '0', 3 => '45', 4 => '60', 5 => '150', 6 => '99']])
            ->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post(route('day-born.publish', '2026-11-29'), [
            'post_to_finance' => '1', 'finance_account_id' => $this->a['4101']->id, 'cash_account_id' => $this->a['1100']->id,
        ])->assertSessionHasNoErrors();

        $this->assertSame(1, Transaction::count());
        $this->assertSame(0, SmsLog::count());
    }

    public function test_vouchers_stay_silent(): void
    {
        $this->actingAs($this->admin)->post(route('vouchers.store'), [
            'voucher_date' => self::TODAY, 'payee' => 'Ama Mensah', 'description' => 'Refund', 'category' => 'Expense',
            'account_id' => $this->a['5201']->id, 'cash_account_id' => $this->a['1100']->id, 'amount' => '20', 'payment_method' => 'Cash',
        ])->assertSessionHasNoErrors();
        $voucher = PaymentVoucher::sole();
        $this->actingAs($this->admin)->patch(route('vouchers.approve', $voucher));
        $this->actingAs($this->admin)->patch(route('vouchers.pay', $voucher));

        $this->assertSame(1, Transaction::count());
        $this->assertSame(0, SmsLog::count());
    }

    public function test_cancelling_or_deleting_a_pledge_sends_nothing(): void
    {
        $pledge = $this->pledge();
        $this->pay($pledge);

        $this->actingAs($this->admin)->patch(route('pledges.cancel', $pledge));
        $this->actingAs($this->admin)->delete(route('pledges.destroy', $pledge));

        $this->assertSame(1, SmsLog::count());
    }

    public function test_only_the_two_payment_screens_call_the_texts(): void
    {
        $callers = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (str_contains(file_get_contents($file->getPathname()), 'PaymentTexts') && $file->getFilename() !== 'PaymentTexts.php') {
                $callers[] = $file->getFilename();
            }
        }
        sort($callers);

        $this->assertSame(['FinanceController.php', 'PledgeController.php'], $callers);
    }
}
