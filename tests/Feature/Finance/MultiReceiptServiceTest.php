<?php

namespace Tests\Feature\Finance;

use App\Exports\FinanceFigures;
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
use App\Services\WeeklyReport\WeeklyReport;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/** Saving several payments as one receipt. Today is 30 November 2026. */
class MultiReceiptServiceTest extends TestCase
{
    use RefreshDatabase;

    private const TODAY = '2026-11-30';

    private User $admin;
    private Member $ama;
    private Member $kofi;
    private Harvest $harvest;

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
        $this->account('1410', 'Computers', 'Asset');
        $this->account('4200', 'Tithe', 'Income');
        $this->account('4300', 'Harvest', 'Income');
        $this->account('4712', 'Seed Sowing', 'Income');
        $this->account('5201', 'General Expense', 'Expense');

        $this->ama = Member::create(['first_name' => 'Ama', 'last_name' => 'Mensah', 'phone' => '0241234567']);
        $this->kofi = Member::create(['first_name' => 'Kofi', 'last_name' => 'Owusu', 'phone' => '0207654321']);
        $this->harvest = Harvest::create(['name' => 'Harvest 2026', 'year' => 2026, 'target_amount' => 1000, 'status' => 'Active']);
    }

    private function account(string $code, string $name, string $type, bool $group = false, ?int $parent = null): Account
    {
        return $this->a[$code] = Account::create(['code' => $code, 'name' => $name, 'type' => $type, 'parent_id' => $parent,
            'is_group' => $group, 'is_active' => true, 'sort_order' => (int) $code]);
    }

    private function pledge(?Member $member = null, array $more = []): Pledge
    {
        return Pledge::create($more + [
            'member_id' => ($member ?? $this->ama)->id, 'pledge_purpose_id' => PledgePurpose::firstOrCreate(['name' => 'Harvest'])->id,
            'harvest_id' => $this->harvest->id, 'amount_pledged' => 500, 'date_pledged' => '2026-11-01', 'status' => 'Active',
        ]);
    }

    private function tithe(string $amount = '500.00'): array
    {
        return ['type' => 'Tithe', 'account_id' => $this->a['4200']->id, 'amount' => $amount];
    }

    private function seedLine(string $amount = '50.00'): array
    {
        return ['type' => 'Seed', 'account_id' => $this->a['4712']->id, 'amount' => $amount];
    }

    private function harvestLine(string $amount = '200.00', array $more = []): array
    {
        return $more + ['type' => 'Harvest', 'account_id' => $this->a['4300']->id, 'amount' => $amount, 'harvest_id' => $this->harvest->id];
    }

    private function form(array $lines, array $more = []): array
    {
        return $more + [
            'form_token' => (string) Str::uuid(), 'member_id' => $this->ama->id, 'transaction_date' => self::TODAY,
            'payment_method' => 'Cash', 'cash_account_id' => $this->a['1100']->id, 'lines' => $lines,
        ];
    }

    private function save(array $lines, array $more = []): PaymentReceipt
    {
        return app(MultiReceipt::class)->save($this->form($lines, $more), $this->admin->id);
    }

    /** @return array<string, list<string>> the validation errors the save was refused with */
    private function refused(array $lines, array $more = []): array
    {
        $before = $this->counts();
        try {
            $this->save($lines, $more);
        } catch (ValidationException $e) {
            $this->assertSame($before, $this->counts(), 'a refused receipt must leave nothing behind');

            return $e->errors();
        }
        $this->fail('The receipt was saved.');
    }

    private function counts(): array
    {
        return [PaymentReceipt::count(), Transaction::withTrashed()->count(), JournalEntry::count(), PledgePayment::count(), Pledge::count()];
    }

    /** @return list<array{0: string, 1: float, 2: float}> */
    private function ledger(Transaction $transaction): array
    {
        $entry = JournalEntry::with('lines.account')->where('source_type', 'transaction')->where('source_id', $transaction->id)->sole();

        return $entry->lines->map(fn ($l) => [$l->account->code, (float) $l->debit, (float) $l->credit])
            ->sortBy(fn ($l) => $l[0])->values()->all();
    }

    public function test_tithe_and_harvest_post_two_entries_and_move_the_members_pledge(): void
    {
        $pledge = $this->pledge();
        $other = $this->pledge($this->kofi);

        $receipt = $this->save([$this->tithe(), $this->harvestLine()]);

        $this->assertSame(PaymentReceipt::numberFor($receipt->id), $receipt->number);
        $this->assertMatchesRegularExpression('/^RCT-\d{5}$/', $receipt->number);

        [$tithe, $harvest] = $receipt->lines()->get()->all();
        foreach ([$tithe, $harvest] as $line) {
            $this->assertSame([$receipt->number, 'Income', 'Confirmed', 'Cash', $this->ama->id, $this->admin->id, self::TODAY],
                [$line->receipt_number, $line->category, $line->status, $line->payment_method, $line->member_id, $line->recorded_by, $line->transaction_date->toDateString()]);
        }
        $this->assertNotSame($tithe->reference, $harvest->reference);
        $this->assertSame([['1100', 500.0, 0.0], ['4200', 0.0, 500.0]], $this->ledger($tithe));
        $this->assertSame([['1100', 200.0, 0.0], ['4300', 0.0, 200.0]], $this->ledger($harvest));
        $this->assertSame(2, JournalEntry::count());

        $payment = PledgePayment::sole();
        $this->assertSame([$pledge->id, $harvest->id], [$payment->pledge_id, $payment->transaction_id]);
        $this->assertSame(300.0, (float) $pledge->fresh()->balance);
        $this->assertSame(500.0, (float) $other->fresh()->balance);
    }

    public function test_a_refusal_on_the_last_line_leaves_nothing_behind(): void
    {
        $this->pledge();

        $errors = $this->refused([$this->tithe(), $this->seedLine(), $this->harvestLine('650.00')]);

        $this->assertArrayHasKey('lines.2.accept_increase', $errors);
    }

    public function test_a_crash_on_the_last_line_leaves_nothing_behind(): void
    {
        $this->pledge();
        Transaction::creating(function (Transaction $t) {
            if ($t->type === 'Seed') {
                throw new RuntimeException('the disk is on fire');
            }
        });

        try {
            $this->save([$this->tithe(), $this->harvestLine(), $this->seedLine()]);
            $this->fail('The receipt was saved.');
        } catch (RuntimeException $e) {
            $this->assertSame('the disk is on fire', $e->getMessage());
        }

        $this->assertSame([0, 0, 0, 0, 1], $this->counts());
    }

    public function test_the_same_form_twice_is_one_receipt(): void
    {
        $token = (string) Str::uuid();

        $first = $this->save([$this->tithe(), $this->seedLine()], ['form_token' => $token]);
        $again = $this->save([$this->tithe(), $this->seedLine()], ['form_token' => $token]);

        $this->assertTrue($first->is($again));
        $this->assertSame([1, 2, 2, 0, 0], $this->counts());
    }

    public function test_a_taken_txn_number_is_retried(): void
    {
        $taken = Transaction::create(['type' => 'Tithe', 'category' => 'Income', 'amount' => 1, 'transaction_date' => self::TODAY,
            'payment_method' => 'Cash', 'status' => 'Pending', 'recorded_by' => $this->admin->id]);
        $calls = 0;
        Transaction::creating(function (Transaction $t) use (&$calls, $taken) {
            if (++$calls === 2) {
                $t->reference = $taken->reference;   // as if another officer's save got there first
            }
        });

        $receipt = $this->save([$this->tithe(), $this->seedLine()]);

        $this->assertSame(4, $calls);   // line 1, line 2 (taken), then both lines again
        $this->assertSame(2, $receipt->lines()->count());
        $this->assertSame([1, 3, 2, 0, 0], $this->counts());
    }

    public function test_another_members_pledge_is_refused(): void
    {
        $theirs = $this->pledge($this->kofi);

        $errors = $this->refused([$this->tithe(), $this->harvestLine(more: ['pledge_id' => (string) $theirs->id])]);

        $this->assertArrayHasKey('lines.1.pledge_id', $errors);
    }

    public function test_a_pledge_under_a_name_only_is_not_taken(): void
    {
        $named = $this->pledge(more: ['member_id' => null, 'pledger_name' => 'Ama Mensah']);

        foreach ([[], ['pledge_id' => (string) $named->id]] as $choice) {
            $errors = $this->refused([$this->tithe(), $this->harvestLine(more: $choice)]);
            $this->assertArrayHasKey('lines.1.pledge_id', $errors);
        }
        $this->assertNull($named->fresh()->member_id);
    }

    public function test_a_cancelled_pledge_is_refused(): void
    {
        $pledge = $this->pledge(more: ['status' => 'Cancelled']);

        $errors = $this->refused([$this->tithe(), $this->harvestLine(more: ['pledge_id' => (string) $pledge->id])]);

        $this->assertArrayHasKey('lines.1.pledge_id', $errors);
    }

    public function test_the_same_pledge_twice_is_refused_whether_chosen_or_found(): void
    {
        $pledge = $this->pledge();

        $errors = $this->refused([$this->harvestLine('100.00', ['pledge_id' => (string) $pledge->id]), $this->harvestLine('100.00')]);

        $this->assertStringContainsString('Line 1 already pays into this pledge', $errors['lines.1.pledge_id'][0]);
    }

    public function test_two_giver_lines_for_one_harvest_are_refused(): void
    {
        $errors = $this->refused([$this->harvestLine('100.00'), $this->harvestLine('100.00')]);

        $this->assertStringContainsString('Line 1 already records a gift', $errors['lines.1.pledge_id'][0]);
    }

    public function test_two_pledges_of_the_member_need_a_choice_and_can_both_be_paid(): void
    {
        $one = $this->pledge();
        $two = $this->pledge();

        $this->assertArrayHasKey('lines.0.pledge_id', $this->refused([$this->harvestLine(), $this->tithe()]));

        $this->save([$this->harvestLine('100.00', ['pledge_id' => (string) $one->id]), $this->harvestLine('150.00', ['pledge_id' => (string) $two->id])]);

        $this->assertSame([400.0, 350.0], [(float) $one->fresh()->balance, (float) $two->fresh()->balance]);
    }

    public function test_over_the_balance_needs_the_tick_on_that_line(): void
    {
        $pledge = $this->pledge();

        $this->assertArrayHasKey('lines.1.accept_increase', $this->refused([$this->tithe(), $this->harvestLine('650.00')]));

        $this->save([$this->tithe(), $this->harvestLine('650.00', ['accept_increase' => '1'])]);

        $this->assertSame(650.0, (float) $pledge->fresh()->amount_pledged);
        $this->assertSame(150.0, (float) PledgePayment::sole()->pledge_increase);
    }

    public function test_a_member_with_no_pledge_is_recorded_as_a_harvest_giver(): void
    {
        $this->save([$this->tithe(), $this->harvestLine()]);

        $pledge = Pledge::sole();
        $this->assertTrue($pledge->isGiver());
        $this->assertSame([$this->ama->id, 200.0], [$pledge->member_id, (float) $pledge->amount_pledged]);
    }

    public static function badInput(): array
    {
        return [
            'one line'               => ['lines', fn (self $t) => [[$t->tithe()], []]],
            'no member'              => ['member_id', fn (self $t) => [[$t->tithe(), $t->seedLine()], ['member_id' => null]]],
            'no paid-into'           => ['cash_account_id', fn (self $t) => [[$t->tithe(), $t->seedLine()], ['cash_account_id' => null]]],
            'paid into income'       => ['cash_account_id', fn (self $t) => [[$t->tithe(), $t->seedLine()], ['cash_account_id' => $t->a['4200']->id]]],
            'paid into computers'    => ['cash_account_id', fn (self $t) => [[$t->tithe(), $t->seedLine()], ['cash_account_id' => $t->a['1410']->id]]],
            'expense type'           => ['lines.1.type', fn (self $t) => [[$t->tithe(), ['type' => 'Expense', 'account_id' => $t->a['5201']->id, 'amount' => 5]], []]],
            'account of other type'  => ['lines.1.account_id', fn (self $t) => [[$t->tithe(), ['account_id' => $t->a['4200']->id] + $t->seedLine()], []]],
            'asset as line account'  => ['lines.1.account_id', fn (self $t) => [[$t->tithe(), ['account_id' => $t->a['1410']->id] + $t->seedLine()], []]],
            'no line account'        => ['lines.1.account_id', fn (self $t) => [[$t->tithe(), ['account_id' => null] + $t->seedLine()], []]],
            'zero amount'            => ['lines.1.amount', fn (self $t) => [[$t->tithe(), $t->seedLine('0')], []]],
            'harvest without one'    => ['lines.1.harvest_id', fn (self $t) => [[$t->tithe(), $t->harvestLine(more: ['harvest_id' => null])], []]],
        ];
    }

    #[DataProvider('badInput')]
    public function test_bad_input_is_refused_on_the_right_field(string $field, callable $build): void
    {
        [$lines, $more] = $build($this);

        $this->assertArrayHasKey($field, $this->refused($lines, $more));
    }

    public function test_a_closed_harvest_is_refused(): void
    {
        $this->harvest->update(['status' => 'Cancelled']);

        $this->assertArrayHasKey('lines.1.harvest_id', $this->refused([$this->tithe(), $this->harvestLine()]));
    }

    public function test_weekly_report_monthly_statement_and_balance_sheet_are_the_same_as_one_by_one(): void
    {
        $this->pledge();
        $lines = [$this->tithe('512.35'), $this->harvestLine('200.10'), $this->seedLine('49.55')];

        DB::beginTransaction();
        foreach ($lines as $line) {
            $this->post(route('finance.store'), $line + [
                'category' => 'Income', 'cash_account_id' => $this->a['1100']->id, 'member_id' => $this->ama->id,
                'transaction_date' => self::TODAY, 'payment_method' => 'Cash', 'status' => 'Confirmed',
            ])->assertSessionHasNoErrors()->assertRedirect();
        }
        $this->assertSame(3, Transaction::whereNull('receipt_number')->count());
        $oneByOne = $this->reports();
        DB::rollBack();

        $this->assertSame(0, Transaction::count());
        $this->save($lines);
        $combined = $this->reports();

        $this->assertSame(762.0, (float) $combined['weekly']['total_receipts']);
        $this->assertSame($oneByOne['weekly'], $combined['weekly']);
        $this->assertSame($oneByOne['monthly'], $combined['monthly']);
        $this->assertSame($oneByOne['balance_sheet'], $combined['balance_sheet']);
    }

    private function reports(): array
    {
        $view = $this->get(route('finance.balance-sheet', ['as_of' => self::TODAY]))->assertOk();
        $sheet = [];
        foreach (['assets', 'liabilities', 'equity'] as $part) {
            $sheet[$part] = $view->viewData($part)->mapWithKeys(fn ($r) => [$r->account->code => round($r->balance, 2)])->all();
        }
        foreach (['totalAssets', 'totalLiabilities', 'totalEquity', 'surplus'] as $figure) {
            $sheet[$figure] = round($view->viewData($figure), 2);
        }
        $sheet['balanced'] = $view->viewData('balanced');

        return [
            'weekly'        => $this->withoutNumbering(app(WeeklyReport::class)->build('2026-11-24', self::TODAY)),
            'monthly'       => $this->withoutNumbering((new FinanceFigures(2026))->build()),
            'balance_sheet' => $sheet,
        ];
    }

    /** Everything a report says, less the TXN / JE numbers and row ids, which two runs never share. */
    private function withoutNumbering(mixed $value): mixed
    {
        $value = json_decode(json_encode($value), true);
        $strip = function (mixed $node) use (&$strip) {
            if (! is_array($node)) {
                return $node;
            }
            $out = [];
            foreach ($node as $key => $child) {
                if (in_array($key, ['id', 'reference', 'description', 'transaction_id', 'journal_entry_id', 'created_at', 'updated_at'], true)) {
                    continue;
                }
                $out[$key] = $strip($child);
            }

            return $out;
        };

        return $strip($value);
    }
}
