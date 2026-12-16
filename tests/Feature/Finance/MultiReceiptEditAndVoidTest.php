<?php

namespace Tests\Feature\Finance;

use App\Models\Account;
use App\Models\Harvest;
use App\Models\JournalEntry;
use App\Models\Member;
use App\Models\PaymentReceipt;
use App\Models\Pledge;
use App\Models\PledgePayment;
use App\Models\PledgePurpose;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Finance\MultiReceipt;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/** Changing and voiding the payments on a receipt, and finding them again. */
class MultiReceiptEditAndVoidTest extends TestCase
{
    use RefreshDatabase;

    private const TODAY = '2026-11-30';

    private User $admin;
    private Member $ama;
    private Member $kofi;
    private Harvest $harvest;
    private Pledge $pledge;
    private PaymentReceipt $receipt;
    private Transaction $tithe;
    private Transaction $harvestLine;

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
        $this->account('1200', 'Bank', 'Asset', false, $group->id);
        $this->account('4200', 'Tithe', 'Income');
        $this->account('4300', 'Harvest', 'Income');
        $this->account('4712', 'Seed Sowing', 'Income');

        $this->ama = Member::create(['first_name' => 'Ama', 'last_name' => 'Mensah', 'phone' => '0241234567']);
        $this->kofi = Member::create(['first_name' => 'Kofi', 'last_name' => 'Owusu', 'phone' => '0207654321']);
        $this->harvest = Harvest::create(['name' => 'Harvest 2026', 'year' => 2026, 'target_amount' => 1000, 'status' => 'Active']);
        $this->pledge = $this->pledgeFor($this->ama);

        $this->receipt = app(MultiReceipt::class)->save([
            'form_token' => (string) Str::uuid(), 'member_id' => $this->ama->id, 'transaction_date' => self::TODAY,
            'payment_method' => 'Cash', 'cash_account_id' => $this->a['1100']->id,
            'lines' => [
                ['type' => 'Tithe', 'account_id' => $this->a['4200']->id, 'amount' => '500.00'],
                ['type' => 'Harvest', 'account_id' => $this->a['4300']->id, 'amount' => '200.00', 'harvest_id' => $this->harvest->id],
            ],
        ], $this->admin->id);
        [$this->tithe, $this->harvestLine] = $this->receipt->lines()->get()->all();
    }

    private function account(string $code, string $name, string $type, bool $group = false, ?int $parent = null): Account
    {
        return $this->a[$code] = Account::create(['code' => $code, 'name' => $name, 'type' => $type, 'parent_id' => $parent,
            'is_group' => $group, 'is_active' => true, 'sort_order' => (int) $code]);
    }

    private function pledgeFor(Member $member): Pledge
    {
        return Pledge::create([
            'member_id' => $member->id, 'pledge_purpose_id' => PledgePurpose::firstOrCreate(['name' => 'Harvest'])->id,
            'harvest_id' => $this->harvest->id, 'amount_pledged' => 500, 'date_pledged' => '2026-11-01', 'status' => 'Active',
        ]);
    }

    /** Saves the edit form as prefilled, with the given changes. */
    private function edit(Transaction $transaction, array $changes): TestResponse
    {
        $t = $transaction->fresh();
        $payment = PledgePayment::with('pledge')->where('transaction_id', $t->id)->first();
        $harvest = $t->type === 'Harvest' && $payment ? ['harvest_id' => $payment->pledge->harvest_id, 'pledge_id' => (string) $payment->pledge_id] : [];

        return $this->from(route('finance.edit', $t))->put(route('finance.update', $t), $changes + $harvest + [
            'type' => $t->type, 'category' => $t->category, 'amount' => (string) $t->amount, 'member_id' => $t->member_id, 'payer_name' => $t->payer_name,
            'transaction_date' => $t->transaction_date->toDateString(), 'payment_method' => $t->payment_method, 'status' => $t->status,
            'description' => $t->description,
        ]);
    }

    /** @return list<array{0: string, 1: float, 2: float}> */
    private function ledger(Transaction $transaction): array
    {
        $entry = JournalEntry::with('lines.account')->where('source_type', 'transaction')->where('source_id', $transaction->id)->sole();

        return $entry->lines->map(fn ($l) => [$l->account->code, (float) $l->debit, (float) $l->credit])
            ->sortBy(fn ($l) => $l[0])->values()->all();
    }

    // ── one line ──────────────────────────────────────────────

    public function test_the_amount_of_one_line_can_be_changed(): void
    {
        $this->edit($this->tithe, ['amount' => '450.00'])->assertSessionHasNoErrors()->assertRedirect(route('finance.show', $this->tithe));

        $this->assertSame([['1100', 450.0, 0.0], ['4200', 0.0, 450.0]], $this->ledger($this->tithe));
        $this->assertSame([['1100', 200.0, 0.0], ['4300', 0.0, 200.0]], $this->ledger($this->harvestLine));
    }

    public function test_the_amount_of_the_harvest_line_moves_its_pledge(): void
    {
        $this->edit($this->harvestLine, ['amount' => '260.00'])->assertSessionHasNoErrors();

        $this->assertSame(240.0, (float) $this->pledge->fresh()->balance);
    }

    public function test_the_type_and_account_of_one_line_can_be_changed_together(): void
    {
        $this->edit($this->tithe, ['type' => 'Seed', 'account_id' => $this->a['4712']->id])->assertSessionHasNoErrors();

        $this->assertSame('Seed', $this->tithe->fresh()->type);
        $this->assertSame([['1100', 500.0, 0.0], ['4712', 0.0, 500.0]], $this->ledger($this->tithe));
    }

    public function test_a_new_type_without_an_account_of_that_type_is_refused(): void
    {
        $this->edit($this->tithe, ['type' => 'Seed'])->assertSessionHasErrors('account_id');

        $this->assertSame('Tithe', $this->tithe->fresh()->type);
    }

    public function test_a_line_cannot_become_an_expense(): void
    {
        $this->edit($this->tithe, ['type' => 'Expense'])->assertSessionHasErrors('type');

        $this->assertSame('Tithe', $this->tithe->fresh()->type);
    }

    public static function lockedFields(): array
    {
        return [
            'member'    => [fn (self $t) => ['member_id' => $t->kofi->id]],
            'no member' => [fn (self $t) => ['member_id' => '']],
            'payer'     => [fn (self $t) => ['payer_name' => 'Somebody Else']],
            'date'      => [fn (self $t) => ['transaction_date' => '2026-11-28']],
            'method'    => [fn (self $t) => ['payment_method' => 'Mobile Money']],
            'paid into' => [fn (self $t) => ['cash_account_id' => $t->a['1200']->id]],
            'category'  => [fn (self $t) => ['category' => 'Expense']],
            'status'    => [fn (self $t) => ['status' => 'Pending']],
        ];
    }

    #[DataProvider('lockedFields')]
    public function test_what_belongs_to_the_receipt_is_locked(callable $change): void
    {
        $before = $this->tithe->fresh()->getAttributes();

        $response = $this->edit($this->tithe, $change($this) + ['amount' => '450.00']);

        $response->assertRedirect(route('finance.edit', $this->tithe))->assertSessionHasErrors('receipt_line');
        $this->assertStringContainsString("void receipt {$this->receipt->number} and enter it again", session('errors')->first('receipt_line'));
        $this->assertSame($before, $this->tithe->fresh()->getAttributes());
        $this->assertSame([['1100', 500.0, 0.0], ['4200', 0.0, 500.0]], $this->ledger($this->tithe));
    }

    public function test_the_form_as_the_browser_sends_it_without_the_greyed_out_fields_saves(): void
    {
        $this->put(route('finance.update', $this->tithe), ['type' => 'Tithe', 'amount' => '480.00', 'account_id' => $this->a['4200']->id])
            ->assertSessionHasNoErrors()->assertRedirect(route('finance.show', $this->tithe));

        $t = $this->tithe->fresh();
        $this->assertSame(['480.00', $this->ama->id, self::TODAY, 'Cash', 'Confirmed'],
            [$t->amount, $t->member_id, $t->transaction_date->toDateString(), $t->payment_method, $t->status]);
    }

    public function test_the_edit_page_says_which_fields_are_locked(): void
    {
        $html = $this->get(route('finance.edit', $this->tithe))->assertOk()
            ->assertSee('This payment is one line of receipt')->assertSee('void the receipt and enter it again')
            ->assertSee('field.disabled = true', false)->getContent();

        $this->assertMatchesRegularExpression('/<select name="type".*?<\/select>/s', $html);
        preg_match('/<select name="type".*?<\/select>/s', $html, $types);
        $this->assertStringContainsString('value="Seed"', $types[0]);
        $this->assertStringNotContainsString('value="Expense"', $types[0]);
    }

    public function test_an_ordinary_payments_edit_page_says_nothing_about_receipts(): void
    {
        $single = Transaction::create(['type' => 'Tithe', 'category' => 'Income', 'amount' => 10, 'transaction_date' => self::TODAY,
            'payment_method' => 'Cash', 'status' => 'Confirmed', 'recorded_by' => $this->admin->id]);

        $this->get(route('finance.edit', $single))->assertOk()->assertDontSee('one line of receipt')->assertDontSee('field.disabled = true', false);
    }

    public function test_the_pledge_page_cannot_change_the_date_or_method_of_a_line(): void
    {
        $payment = PledgePayment::sole();

        foreach ([['payment_date' => '2026-11-27'], ['payment_method' => 'Cheque']] as $change) {
            $this->patch(route('pledges.payments.update', [$this->pledge, $payment]), $change + [
                'amount' => '240.00', 'payment_date' => self::TODAY, 'payment_method' => 'Cash',
            ])->assertSessionHasErrors('receipt_line');

            $this->assertSame('200.00', $payment->fresh()->amount);
            $this->assertSame([self::TODAY, 'Cash'], [$payment->fresh()->payment_date->toDateString(), $payment->fresh()->payment_method]);
        }
    }

    public function test_the_pledge_page_can_still_change_the_amount_of_a_line(): void
    {
        $payment = PledgePayment::sole();

        $this->patch(route('pledges.payments.update', [$this->pledge, $payment]), [
            'amount' => '240.00', 'payment_date' => self::TODAY, 'payment_method' => 'Cash',
        ])->assertSessionHasNoErrors();

        $this->assertSame('240.00', $this->harvestLine->fresh()->amount);
    }

    public function test_a_line_cannot_be_moved_to_someone_elses_pledge(): void
    {
        $theirs = $this->pledgeFor($this->kofi);

        $this->edit($this->harvestLine, ['pledge_id' => (string) $theirs->id])->assertSessionHasErrors('pledge_id');

        $this->assertSame($this->pledge->id, PledgePayment::sole()->pledge_id);
    }

    public function test_two_lines_cannot_be_edited_onto_the_same_pledge(): void
    {
        $this->edit($this->tithe, ['type' => 'Harvest', 'account_id' => $this->a['4300']->id, 'amount' => '50.00',
            'harvest_id' => $this->harvest->id, 'pledge_id' => (string) $this->pledge->id])->assertSessionHasErrors('pledge_id');

        $this->assertSame('Tithe', $this->tithe->fresh()->type);
        $this->assertSame($this->harvestLine->id, PledgePayment::sole()->transaction_id);
        $this->assertSame([['1100', 500.0, 0.0], ['4200', 0.0, 500.0]], $this->ledger($this->tithe));
    }

    public function test_voiding_one_line_leaves_the_others_and_the_number(): void
    {
        $this->delete(route('finance.destroy', $this->harvestLine))->assertRedirect(route('finance.index'));

        $this->assertSame([$this->tithe->id], $this->receipt->lines()->pluck('id')->all());
        $this->assertSame([1, 0], [JournalEntry::count(), PledgePayment::count()]);
        $this->assertSame(500.0, (float) $this->pledge->fresh()->balance);
        $this->get(route('finance.receipts.show', $this->receipt))->assertOk()
            ->assertSee($this->receipt->number)->assertSee('GH₵ 500.00')->assertSee('Voided, not in the total')->assertDontSee('700.00');
    }

    // ── the whole receipt ─────────────────────────────────────

    public function test_voiding_the_receipt_removes_every_line_entry_and_pledge_payment(): void
    {
        $this->delete(route('finance.receipts.destroy', $this->receipt))
            ->assertRedirect(route('finance.receipts.show', $this->receipt))->assertSessionHas('success', "Receipt {$this->receipt->number} voided.");

        $this->assertSoftDeleted($this->tithe);
        $this->assertSoftDeleted($this->harvestLine);
        $this->assertSame([0, 0], [JournalEntry::count(), PledgePayment::count()]);
        $this->assertSame(500.0, (float) $this->pledge->fresh()->balance);
        $this->assertModelExists($this->receipt);
        $this->get(route('finance.receipts.show', $this->receipt))->assertOk()->assertSee('Every payment on this receipt has been voided.');
        $this->get(route('finance.receipts.print', $this->receipt))->assertOk()->assertSee('Voided')->assertDontSee('Total Received');
    }

    public function test_voiding_twice_is_harmless(): void
    {
        $this->delete(route('finance.receipts.destroy', $this->receipt));

        $this->delete(route('finance.receipts.destroy', $this->receipt))
            ->assertSessionHas('success', "Receipt {$this->receipt->number} was already voided.");
    }

    public function test_if_one_line_cannot_be_voided_none_is(): void
    {
        Transaction::deleting(function (Transaction $t) {
            if ($t->type === 'Harvest') {
                throw new RuntimeException('no');
            }
        });

        $this->delete(route('finance.receipts.destroy', $this->receipt))->assertStatus(500);

        $this->assertSame(2, $this->receipt->lines()->count());
        $this->assertSame([2, 1], [JournalEntry::count(), PledgePayment::count()]);
    }

    public function test_voiding_the_receipt_needs_delete_finance(): void
    {
        $officer = User::factory()->create();
        $officer->givePermissionTo('view finance', 'create finance', 'edit finance');

        $this->actingAs($officer)->get(route('finance.receipts.show', $this->receipt))->assertOk()->assertDontSee('Void whole receipt');
        $this->actingAs($officer)->delete(route('finance.receipts.destroy', $this->receipt))->assertForbidden();
        $this->assertSame(2, $this->receipt->lines()->count());

        $this->actingAs($this->admin)->get(route('finance.receipts.show', $this->receipt))->assertOk()->assertSee('Void whole receipt');
    }

    // ── finding them ──────────────────────────────────────────

    public function test_the_list_its_totals_and_its_pdf_filter_by_receipt_number(): void
    {
        $single = Transaction::create(['type' => 'Tithe', 'category' => 'Income', 'amount' => 999, 'transaction_date' => self::TODAY,
            'payment_method' => 'Cash', 'status' => 'Confirmed', 'recorded_by' => $this->admin->id]);

        $response = $this->get(route('finance.index', ['search' => $this->receipt->number]))->assertOk();

        $this->assertSame([$this->harvestLine->id, $this->tithe->id], $response->viewData('transactions')->pluck('id')->all());
        $this->assertSame(700.0, (float) $response->viewData('stats')['total_income']);

        $seen = null;
        view()->composer('finance.pdf', function ($view) use (&$seen) {
            $seen = collect($view->getData()['transactions'])->pluck('id')->sort()->values()->all();
        });
        $this->get(route('finance.pdf', ['search' => $this->receipt->number]))->assertOk();
        set_time_limit(0);   // exportPdf() sets a 55 second limit, which would otherwise cut off the tests after this one
        $this->assertSame([$this->tithe->id, $this->harvestLine->id], $seen);
    }
}
