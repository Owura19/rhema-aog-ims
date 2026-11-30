<?php

namespace Tests\Feature\Finance;

use App\Models\Account;
use App\Models\PaymentVoucher;
use App\Models\Transaction;
use App\Models\User;
use App\Services\WeeklyReport\WeeklyReport;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The number written on a paper payment voucher: recorded on the voucher, shown on the weekly notes. */
class PaperVoucherNumberTest extends TestCase
{
    use RefreshDatabase;

    private const WEEK = ['from' => '2026-10-05', 'to' => '2026-10-11'];

    private User $admin;
    private Account $cash;
    private Account $expense;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = User::factory()->create()->assignRole('Super Admin');

        $group = Account::create(['code' => '1000', 'name' => 'CURRENT ASSETS', 'type' => 'Asset', 'is_group' => true, 'is_active' => true, 'sort_order' => 1000]);
        $this->cash = Account::create(['code' => '1523', 'name' => 'AKRB (51)', 'type' => 'Asset', 'parent_id' => $group->id, 'is_group' => false, 'is_active' => true, 'sort_order' => 1523]);
        $this->expense = Account::create(['code' => '5307', 'name' => 'Repairs', 'type' => 'Expense', 'is_group' => false, 'is_active' => true, 'sort_order' => 5307]);
    }

    private function form(array $more = []): array
    {
        return $more + [
            'voucher_date' => '2026-10-07', 'payee' => 'The carpenter', 'description' => 'Benches', 'category' => 'Expense',
            'account_id' => $this->expense->id, 'cash_account_id' => $this->cash->id, 'amount' => '75.50', 'payment_method' => 'Cash',
        ];
    }

    private function create(array $more = []): PaymentVoucher
    {
        $this->actingAs($this->admin)->post(route('vouchers.store'), $this->form($more))->assertSessionHasNoErrors();

        return PaymentVoucher::latest('id')->first();
    }

    private function pay(PaymentVoucher $voucher): PaymentVoucher
    {
        $this->actingAs($this->admin)->patch(route('vouchers.approve', $voucher));
        $this->actingAs($this->admin)->patch(route('vouchers.pay', $voucher));
        $this->assertSame('Paid', $voucher->fresh()->status);

        return $voucher->fresh();
    }

    private function edit(PaymentVoucher $voucher, array $more = [])
    {
        return $this->actingAs($this->admin)->patch(route('vouchers.update', $voucher), $this->form($more));
    }

    /** Everything about the money: the transactions and the ledger. */
    private function books(): array
    {
        return array_map(
            fn (string $table) => DB::table($table)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            ['transactions', 'journal_entries', 'journal_lines'],
        );
    }

    /** The "Voucher no." cells of the notes page. */
    private function shownNumbers(): array
    {
        $html = $this->actingAs($this->admin)->get(route('finance.weekly-report', self::WEEK))->assertOk()->getContent();
        preg_match_all('~<td data-label="Voucher no\.">(.*?)</td>~s', $html, $found);

        return array_map(fn (string $cell) => html_entity_decode(trim($cell)), $found[1]);
    }

    public function test_the_field_is_on_the_create_and_edit_screens_and_is_not_required(): void
    {
        $voucher = $this->create();

        foreach ([route('vouchers.create'), route('vouchers.edit', $voucher)] as $url) {
            $page = $this->actingAs($this->admin)->get($url)->assertOk()
                ->assertSeeInOrder(['Paper voucher no.', 'name="paper_voucher_no"', 'maxlength="30"', 'The number written on the paper voucher'], false);
            preg_match('~<input[^>]*name="paper_voucher_no"[^>]*>~', $page->getContent(), $input);
            $this->assertStringNotContainsString('required', $input[0]);
        }
        $this->assertNull($voucher->paper_voucher_no);
    }

    public function test_it_saves_when_a_voucher_is_created(): void
    {
        $voucher = $this->create(['paper_voucher_no' => '000 1902']);

        $this->assertSame('000 1902', $voucher->paper_voucher_no);
        $this->assertStringStartsWith('PV-', $voucher->voucher_no);
        $this->actingAs($this->admin)->get(route('vouchers.show', $voucher))->assertSeeInOrder(['Paper voucher no.', '000 1902']);
    }

    public function test_it_saves_changes_and_can_be_cleared_on_edit(): void
    {
        $voucher = $this->create();

        $this->edit($voucher, ['paper_voucher_no' => '000 1902'])->assertSessionHasNoErrors();
        $this->assertSame('000 1902', $voucher->fresh()->paper_voucher_no);
        $this->actingAs($this->admin)->get(route('vouchers.edit', $voucher))->assertSee('value="000 1902"', false);

        $this->edit($voucher, ['paper_voucher_no' => '000 1903'])->assertSessionHasNoErrors();
        $this->assertSame('000 1903', $voucher->fresh()->paper_voucher_no);

        $this->edit($voucher, ['paper_voucher_no' => ''])->assertSessionHasNoErrors();
        $this->assertNull($voucher->fresh()->paper_voucher_no);
    }

    public function test_thirty_characters_are_accepted_and_more_are_refused(): void
    {
        $voucher = $this->create(['paper_voucher_no' => str_repeat('9', 30)]);
        $this->assertSame(str_repeat('9', 30), $voucher->paper_voucher_no);

        $this->actingAs($this->admin)->post(route('vouchers.store'), $this->form(['paper_voucher_no' => str_repeat('9', 31)]))
            ->assertSessionHasErrors('paper_voucher_no');
        $this->assertSame(1, PaymentVoucher::count());

        $this->edit($voucher, ['paper_voucher_no' => str_repeat('8', 31)])->assertSessionHasErrors('paper_voucher_no');
        $this->assertSame(str_repeat('9', 30), $voucher->fresh()->paper_voucher_no);

        $this->followingRedirects()->actingAs($this->admin)->from(route('vouchers.create'))
            ->post(route('vouchers.store'), $this->form(['paper_voucher_no' => str_repeat('9', 31)]))
            ->assertSee('must not be greater than 30 characters');
    }

    public function test_the_notes_show_the_paper_number_then_the_system_number_then_a_dash(): void
    {
        $this->pay($this->create(['paper_voucher_no' => '000 1902', 'voucher_date' => '2026-10-05']));
        $system = $this->pay($this->create(['voucher_date' => '2026-10-06']));
        // A payment recorded in Finance, with no voucher at all.
        $this->actingAs($this->admin)->post(route('finance.store'), [
            'type' => 'Expense', 'category' => 'Expense', 'account_id' => $this->expense->id, 'cash_account_id' => $this->cash->id,
            'amount' => '5.00', 'transaction_date' => '2026-10-07', 'payment_method' => 'Cash', 'status' => 'Confirmed',
        ])->assertSessionHasNoErrors();

        $this->assertSame(['000 1902', $system->voucher_no, '—'], $this->shownNumbers());
    }

    public function test_the_report_amounts_are_the_same_with_and_without_it(): void
    {
        $first = $this->pay($this->create());
        $this->pay($this->create(['amount' => '20.25', 'voucher_date' => '2026-10-09']));
        $report = fn () => app(WeeklyReport::class)->build(self::WEEK['from'], self::WEEK['to']);
        $without = $report();
        $books = $this->books();

        $this->edit($first, ['paper_voucher_no' => '000 1902'])->assertSessionHasNoErrors();
        $with = $report();

        $this->assertSame($books, $this->books());
        $this->assertSame('000 1902', $with['payments'][0]['rows'][0]['paper_voucher_no']);
        $with['payments'][0]['rows'][0]['paper_voucher_no'] = null;
        $this->assertSame($without, $with);
        $this->assertSame(95.75, $with['total_payments']);
    }

    public function test_adding_it_does_not_undo_a_correction_made_in_finance(): void
    {
        $voucher = $this->pay($this->create());
        $other = Account::create(['code' => '5201', 'name' => 'General Expense', 'type' => 'Expense', 'is_group' => false, 'is_active' => true, 'sort_order' => 5201]);
        $this->actingAs($this->admin)->put(route('finance.update', $voucher->transaction_id), [
            'type' => 'Expense', 'category' => 'Expense', 'account_id' => $other->id, 'cash_account_id' => $this->cash->id,
            'amount' => '70.00', 'transaction_date' => '2026-10-07', 'payment_method' => 'Cash', 'status' => 'Confirmed',
            'description' => 'Corrected', 'payer_name' => 'The carpenter',
        ])->assertSessionHasNoErrors();
        $books = $this->books();

        $this->edit($voucher, ['paper_voucher_no' => '000 1902'])->assertSessionHasNoErrors();

        $this->assertSame($books, $this->books());
        $this->assertSame('000 1902', $voucher->fresh()->paper_voucher_no);
    }

    public function test_other_changes_to_a_paid_voucher_still_update_its_transaction(): void
    {
        $voucher = $this->pay($this->create());

        $this->edit($voucher, ['paper_voucher_no' => '000 1902', 'amount' => '90.00'])->assertSessionHasNoErrors();

        $this->assertSame('90.00', Transaction::findOrFail($voucher->transaction_id)->amount);
        $this->assertSame(90.0, app(WeeklyReport::class)->build(self::WEEK['from'], self::WEEK['to'])['total_payments']);
    }

    public function test_who_may_create_and_edit_vouchers_is_unchanged(): void
    {
        $voucher = $this->create();
        $officer = User::factory()->create()->assignRole('Finance Officer');
        $pastor = User::factory()->create()->assignRole('Pastor');

        $this->actingAs($officer)->post(route('vouchers.store'), $this->form(['paper_voucher_no' => '1']))->assertRedirect();
        $this->actingAs($officer)->patch(route('vouchers.update', $voucher), $this->form(['paper_voucher_no' => '2']))->assertForbidden();
        $this->actingAs($pastor)->post(route('vouchers.store'), $this->form())->assertForbidden();
        $this->actingAs($pastor)->get(route('vouchers.show', $voucher))->assertOk();
        $this->assertNull($voucher->fresh()->paper_voucher_no);
    }
}
