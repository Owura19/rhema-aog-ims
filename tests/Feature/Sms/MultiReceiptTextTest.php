<?php

namespace Tests\Feature\Sms;

use App\Contracts\SmsSender;
use App\Jobs\SendSmsJob;
use App\Models\Account;
use App\Models\Harvest;
use App\Models\Member;
use App\Models\PaymentReceipt;
use App\Models\PledgePayment;
use App\Models\SmsLog;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Sms\PaymentTexts;
use App\Services\Sms\SmsService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/** The one text for several payments recorded on a receipt. Today is 30 November 2026. */
class MultiReceiptTextTest extends TestCase
{
    use RefreshDatabase;

    private const TODAY = '2026-11-30';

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
        $this->actingAs($this->admin);

        $group = $this->account('1000', 'CURRENT ASSETS', 'Asset', true);
        $this->account('1100', 'Cash on Hand', 'Asset', false, $group->id);
        $this->account('4200', 'Tithe', 'Income');
        $this->account('4300', 'Harvest', 'Income');
        $this->account('4712', 'Seed Sowing', 'Income');
        $this->account('4412', 'Donation Received', 'Income');

        $this->ama = Member::create(['first_name' => 'Ama', 'last_name' => 'Mensah', 'phone' => '0241234567']);
        Harvest::create(['name' => 'Harvest 2026', 'year' => 2026, 'target_amount' => 1000, 'status' => 'Active']);
    }

    private function account(string $code, string $name, string $type, bool $group = false, ?int $parent = null): Account
    {
        return $this->a[$code] = Account::create(['code' => $code, 'name' => $name, 'type' => $type, 'parent_id' => $parent,
            'is_group' => $group, 'is_active' => true, 'sort_order' => (int) $code]);
    }

    private function line(string $type, string $amount): array
    {
        $code = ['Tithe' => '4200', 'Harvest' => '4300', 'Seed' => '4712', 'Donation' => '4412'][$type];

        return ['type' => $type, 'account_id' => $this->a[$code]->id, 'amount' => $amount]
            + ($type === 'Harvest' ? ['harvest_id' => Harvest::value('id')] : []);
    }

    private function record(array $lines, array $more = []): PaymentReceipt
    {
        $this->post(route('finance.receipts.store'), $more + [
            'form_token' => (string) Str::uuid(), 'member_id' => $this->ama->id, 'transaction_date' => self::TODAY,
            'payment_method' => 'Cash', 'cash_account_id' => $this->a['1100']->id, 'lines' => $lines,
        ])->assertSessionHasNoErrors()->assertRedirect();

        return PaymentReceipt::latest('id')->firstOrFail();
    }

    private function titheAndHarvest(): PaymentReceipt
    {
        return $this->record([$this->line('Tithe', '500'), $this->line('Harvest', '200')]);
    }

    private function lineOf(PaymentReceipt $receipt, string $type): Transaction
    {
        return $receipt->lines()->where('type', $type)->sole();
    }

    private function editAmount(Transaction $line, string $amount): void
    {
        $this->put(route('finance.update', $line), ['type' => $line->type, 'amount' => $amount, 'accept_increase' => '1']
            + ($line->type === 'Harvest' ? ['harvest_id' => Harvest::value('id')] : []))
            ->assertSessionHasNoErrors()->assertRedirect(route('finance.show', $line));
    }

    /** @return list<string> */
    private function sent(): array
    {
        return array_column($this->app->make(SmsSender::class)->messages, 'message');
    }

    private function correction(string $old, string $change): string
    {
        return "Dear Ama, payment RCT-" . str_pad((string) PaymentReceipt::value('id'), 5, '0', STR_PAD_LEFT)
            . " of GHS {$old} on 30 Nov 2026 {$change}. Questions? Contact the church. - Rhema AoG";
    }

    public function test_one_text_for_the_whole_receipt(): void
    {
        $receipt = $this->titheAndHarvest();

        $this->assertSame(["We received GHS 700: Tithe 500, Harvest 200. Receipt {$receipt->number}."], $this->sent());
        $log = SmsLog::sole();
        $this->assertSame(['receipt', "receipt:rct:{$receipt->id}:{$this->ama->id}", SmsLog::SENT, 1], [$log->type, $log->dedupe_key, $log->status, $log->segments]);
    }

    public function test_pesewas_are_shown_when_there_are_any(): void
    {
        $receipt = $this->record([$this->line('Tithe', '1250.50'), $this->line('Harvest', '200')]);

        $this->assertSame(["We received GHS 1,450.50: Tithe 1,250.50, Harvest 200. Receipt {$receipt->number}."], $this->sent());
    }

    public function test_lines_that_are_not_texted_on_their_own_are_left_out(): void
    {
        $receipt = $this->record([$this->line('Tithe', '500'), $this->line('Seed', '50'), $this->line('Donation', '25')]);

        $this->assertSame(["We received GHS 500: Tithe 500. Receipt {$receipt->number}."], $this->sent());
    }

    public function test_nothing_is_sent_when_no_line_qualifies(): void
    {
        $this->record([$this->line('Seed', '50'), $this->line('Donation', '25')]);

        $this->assertSame([], $this->sent());
        $this->assertSame(0, SmsLog::count());
    }

    public function test_seven_days_ago_is_texted_and_eight_is_not(): void
    {
        $this->record([$this->line('Tithe', '500'), $this->line('Seed', '50')], ['transaction_date' => '2026-11-22']);
        $this->assertSame([], $this->sent());

        $this->record([$this->line('Tithe', '500'), $this->line('Seed', '50')], ['transaction_date' => '2026-11-23']);
        $this->assertCount(1, $this->sent());
    }

    public function test_only_a_current_member_is_texted(): void
    {
        Queue::fake();
        $receipt = $this->titheAndHarvest();
        SmsLog::query()->delete();
        $this->ama->delete();

        app(PaymentTexts::class)->receiptSaved($receipt);

        $this->assertSame(0, SmsLog::count());
    }

    public function test_submitting_twice_texts_once(): void
    {
        $token = (string) Str::uuid();
        $this->record([$this->line('Tithe', '500'), $this->line('Harvest', '200')], ['form_token' => $token]);
        $this->record([$this->line('Tithe', '500'), $this->line('Harvest', '200')], ['form_token' => $token]);

        $this->assertCount(1, $this->sent());
    }

    public function test_a_refused_receipt_texts_nobody(): void
    {
        $this->post(route('finance.receipts.store'), ['lines' => [$this->line('Tithe', '500')]])->assertSessionHasErrors();

        $this->assertSame(0, SmsLog::count());
    }

    public function test_a_failing_text_does_not_undo_the_receipt(): void
    {
        $this->mock(SmsService::class)->shouldReceive('queue')->once()->andThrow(new RuntimeException('provider down'));

        $receipt = $this->titheAndHarvest();

        $this->assertSame(2, $receipt->lines()->count());
        $this->assertSame(1, PledgePayment::count());
    }

    public function test_a_text_still_waiting_is_rewritten_when_a_line_changes(): void
    {
        Queue::fake();
        $receipt = $this->titheAndHarvest();

        $this->editAmount($this->lineOf($receipt, 'Tithe'), '450');

        $log = SmsLog::sole();
        $this->assertSame([SmsLog::QUEUED, "We received GHS 650: Tithe 450, Harvest 200. Receipt {$receipt->number}."], [$log->status, $log->message]);
        Queue::assertPushed(SendSmsJob::class, 1);
    }

    public function test_a_text_still_waiting_is_withdrawn_when_the_receipt_is_voided(): void
    {
        Queue::fake();
        $receipt = $this->titheAndHarvest();

        $this->delete(route('finance.receipts.destroy', $receipt))->assertRedirect();

        $log = SmsLog::sole();
        $this->assertSame([SmsLog::SKIPPED, PaymentTexts::WITHDRAWN], [$log->status, $log->skip_reason]);
    }

    public function test_changing_an_amount_after_the_text_went_sends_one_correction_with_the_totals(): void
    {
        $receipt = $this->titheAndHarvest();

        $this->editAmount($this->lineOf($receipt, 'Harvest'), '260');

        $this->assertSame($this->correction('700.00', 'was changed to GHS 760.00'), $this->sent()[1]);
        $this->assertCount(2, $this->sent());
    }

    public function test_voiding_one_line_after_the_text_went_sends_the_new_total(): void
    {
        $receipt = $this->titheAndHarvest();

        $this->delete(route('finance.destroy', $this->lineOf($receipt, 'Harvest')))->assertRedirect();

        $this->assertSame($this->correction('700.00', 'was changed to GHS 500.00'), $this->sent()[1]);
    }

    public function test_voiding_a_line_that_was_never_in_the_text_sends_nothing(): void
    {
        $receipt = $this->record([$this->line('Tithe', '500'), $this->line('Seed', '50')]);

        $this->delete(route('finance.destroy', $this->lineOf($receipt, 'Seed')))->assertRedirect();

        $this->assertCount(1, $this->sent());
    }

    public function test_voiding_the_whole_receipt_after_the_text_went_sends_one_cancellation(): void
    {
        $receipt = $this->titheAndHarvest();

        $this->delete(route('finance.receipts.destroy', $receipt))->assertRedirect();

        $this->assertSame([$this->correction('700.00', 'was cancelled')], array_slice($this->sent(), 1));
    }

    public function test_an_amount_changed_on_the_pledge_page_is_corrected_too(): void
    {
        $this->titheAndHarvest();
        $payment = PledgePayment::sole();

        $this->patch(route('pledges.payments.update', [$payment->pledge_id, $payment]), [
            'amount' => '150', 'payment_date' => self::TODAY, 'payment_method' => 'Cash', 'accept_increase' => '1',
        ])->assertSessionHasNoErrors();

        $this->assertSame($this->correction('700.00', 'was changed to GHS 650.00'), $this->sent()[1]);
    }
}
