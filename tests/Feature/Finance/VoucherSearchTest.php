<?php

namespace Tests\Feature\Finance;

use App\Models\PaymentVoucher;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The search box on the Payment Vouchers list. */
class VoucherSearchTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private int $next = 252;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = User::factory()->create()->assignRole('Super Admin');

        $this->voucher(['payee' => 'Kwabena Carpentry', 'description' => 'Benches for the chapel', 'paper_voucher_no' => 'AB-771', 'amount' => 3200, 'status' => 'Paid']);   // PV-00253
        $this->voucher(['payee' => 'Electricity Company', 'description' => 'Light bill', 'amount' => 450.75, 'status' => 'Pending', 'cheque_number' => 'CHQ-9001']);       // PV-00254
        $this->voucher(['payee' => 'Water Company', 'description' => 'Water bill', 'amount' => 120, 'status' => 'Approved', 'notes' => 'collect the meter slip']);          // PV-00255
    }

    private function voucher(array $attributes = []): PaymentVoucher
    {
        return PaymentVoucher::create($attributes + [
            'voucher_no' => 'PV-' . str_pad(++$this->next, 5, '0', STR_PAD_LEFT), 'voucher_date' => '2026-11-10', 'payee' => 'Someone',
            'description' => 'Something', 'category' => 'Expense', 'amount' => 10, 'payment_method' => 'Cash', 'status' => 'Pending',
        ]);
    }

    private function page(array $query = []): TestResponse
    {
        return $this->actingAs($this->admin)->get(route('vouchers.index', $query))->assertOk();
    }

    /** The voucher numbers listed, lowest first. */
    private function found(array $query): array
    {
        return $this->page($query)->viewData('vouchers')->pluck('voucher_no')->sort()->values()->all();
    }

    public static function searches(): array
    {
        return [
            'payee'                    => ['Carpentry', ['PV-00253']],
            'payee, other case'        => ['kwaBENA', ['PV-00253']],
            'part of two payees'       => ['company', ['PV-00254', 'PV-00255']],
            'purpose'                  => ['for the chapel', ['PV-00253']],
            'voucher number'           => ['PV-00253', ['PV-00253']],
            'part of a voucher number' => ['pv-0025', ['PV-00253', 'PV-00254', 'PV-00255']],
            'paper voucher number'     => ['ab-771', ['PV-00253']],
            'cheque number'            => ['CHQ-9001', ['PV-00254']],
            'notes'                    => ['meter slip', ['PV-00255']],
            'amount'                   => ['3200', ['PV-00253']],
            'amount with commas'       => ['3,200.00', ['PV-00253']],
            'amount with a comma only' => ['3,200', ['PV-00253']],
            'amount with pesewas'      => ['450.75', ['PV-00254']],
            'spaces around'            => ['  Carpentry  ', ['PV-00253']],
            'nothing'                  => ['xyz', []],
        ];
    }

    #[DataProvider('searches')]
    public function test_the_search_finds_vouchers_by_each_field(string $term, array $expected): void
    {
        $this->assertSame($expected, $this->found(['search' => $term]));
    }

    public function test_it_works_together_with_the_status_filter_and_both_stay_filled_in(): void
    {
        $this->assertSame(['PV-00254'], $this->found(['search' => 'company', 'status' => 'Pending']));
        $this->assertSame([], $this->found(['search' => 'Carpentry', 'status' => 'Pending']));   // the OR never escapes the status

        $this->page(['search' => 'company', 'status' => 'Pending'])
            ->assertSee('value="company"', false)
            ->assertSee('<option value="Pending" selected>', false)
            ->assertSee('>Clear</a>', false);
    }

    public function test_clear_shows_only_when_something_is_filtering(): void
    {
        $this->page()->assertDontSee('>Clear</a>', false);
        $this->page(['search' => '', 'status' => ''])->assertDontSee('>Clear</a>', false);
        $this->page(['status' => 'Paid'])->assertSee('>Clear</a>', false);
        $this->page(['search' => 'water'])->assertSee('>Clear</a>', false);
    }

    public function test_it_says_when_nothing_matches(): void
    {
        $this->page(['search' => 'xyz'])->assertSee('No vouchers match "xyz".', false)->assertDontSee('No vouchers yet');
        $this->page(['search' => 'xyz', 'status' => 'Paid'])->assertSee('No vouchers match "xyz" with status Paid.', false);
        $this->page(['status' => 'Rejected'])->assertSee('No vouchers with status Rejected.')->assertDontSee('No vouchers yet');

        PaymentVoucher::query()->delete();
        $this->page()->assertSee('No vouchers yet. Create one to get started.');
    }

    public function test_the_summary_cards_do_not_follow_the_search(): void
    {
        $overall = $this->page()->viewData('stats');

        $this->assertSame([1, 1, 3200.0], [$overall['pending'], $overall['approved'], (float) $overall['paid']]);
        foreach ([['search' => 'xyz'], ['search' => 'water'], ['status' => 'Rejected', 'search' => 'company']] as $query) {
            $this->assertEquals($overall, $this->page($query)->viewData('stats'));
        }
    }

    public function test_wildcard_characters_are_plain_characters(): void
    {
        $this->voucher(['payee' => 'Discount 50% store']);   // PV-00256
        $this->voucher(['payee' => 'snake_case ltd']);       // PV-00257
        $this->voucher(['payee' => 'back\\slash ltd']);      // PV-00258

        $this->assertSame(['PV-00256'], $this->found(['search' => '%']));
        $this->assertSame(['PV-00257'], $this->found(['search' => '_']));
        $this->assertSame(['PV-00258'], $this->found(['search' => '\\']));
        $this->assertSame([], $this->found(['search' => 'W%r']));
        $this->assertSame([], $this->found(['search' => 'W_ter']));
    }

    public function test_pagination_keeps_the_search_and_the_status(): void
    {
        foreach (range(1, 25) as $i) {
            $this->voucher(['payee' => "Caterer {$i}"]);
        }

        $first = $this->page(['search' => 'caterer', 'status' => 'Pending']);
        $this->assertSame([20, 25], [$first->viewData('vouchers')->count(), $first->viewData('vouchers')->total()]);
        $next = $first->viewData('vouchers')->nextPageUrl();
        $this->assertStringContainsString('search=caterer', $next);
        $this->assertStringContainsString('status=Pending', $next);

        $this->assertCount(5, $this->found(['search' => 'caterer', 'status' => 'Pending', 'page' => 2]));
    }

    public function test_the_page_keeps_its_permission_and_a_malformed_search_is_ignored(): void
    {
        $this->actingAs(User::factory()->create())->get(route('vouchers.index', ['search' => 'water']))->assertForbidden();

        $this->assertCount(3, $this->found(['search' => ['water']]));
    }

    public function test_what_is_typed_is_escaped_on_the_page(): void
    {
        $this->page(['search' => '"><script>alert(1)</script>'])->assertDontSee('<script>alert(1)</script>', false);
    }
}
