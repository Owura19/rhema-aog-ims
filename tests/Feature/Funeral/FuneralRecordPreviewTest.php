<?php

namespace Tests\Feature\Funeral;

use App\Models\FuneralMembership;
use App\Models\Member;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * /funeral/record (Stage 4a): find a member, see what they owe by month, and PREVIEW how a typed amount would be split.
 * With the recording switch OFF (tested here) nothing is saved and no Save button shows; the switch-ON save is tested in
 * FuneralReceiptSaveTest. record funeral payments alone opens it. "Today" is 15 Jan 2027.
 */
class FuneralRecordPreviewTest extends TestCase
{
    use FuneralFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-01-15 10:00:00');
        config(['funeral.recording_enabled' => false]);      // a local .env may switch it on; these tests are about the switched-off screen
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function as(string $role): User
    {
        return User::factory()->create(['name' => 'Zz '.$role])->assignRole($role);
    }

    private function page(array $query = [], ?string $role = 'Finance Officer')
    {
        return $this->actingAs($this->as($role))->get(route('funeral.record', $query));
    }

    /** A holding-area member who started in Oct 2026 and has paid nothing: Oct, Nov, Dec owe 30.00. */
    private function owing(array $o = []): FuneralMembership
    {
        return $this->membership($o + ['full_name' => 'Zz Record Owing', 'dues_start' => '2026-10']);
    }

    private function counts(): array
    {
        return collect(['funeral_dues_payments', 'funeral_levy_payments', 'funeral_receipts', 'funeral_changes', 'funeral_levy_liabilities', 'funeral_memberships'])
            ->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all();
    }

    // ── who is allowed ──────────────────────────────────────────────────────

    public function test_record_funeral_payments_alone_opens_it(): void
    {
        foreach (['Finance Officer', 'Funeral Officer', 'Super Admin'] as $role) {
            $this->page([], $role)->assertOk();
        }
    }

    public function test_view_only_and_unrelated_roles_and_guests_are_refused(): void
    {
        foreach (['Pastor', 'Office Staff', 'Usher', 'Data Entry'] as $role) {
            $this->page([], $role)->assertForbidden();
        }
        $this->actingAs(User::factory()->create())->get(route('funeral.record'))->assertForbidden();
    }

    public function test_a_guest_is_sent_to_login(): void
    {
        $this->get(route('funeral.record'))->assertRedirect(route('login'));
    }

    public function test_a_record_only_user_cannot_open_the_funeral_history_pages(): void
    {
        $m = $this->owing();
        $finance = $this->as('Finance Officer');

        foreach (['funeral.index', 'funeral.holding', 'funeral.events', 'funeral.arrears'] as $name) {
            $this->actingAs($finance)->get(route($name))->assertForbidden();
        }
        $this->actingAs($finance)->get(route('funeral.show', $m))->assertForbidden();
        $this->actingAs($finance)->get(route('funeral.levies.preview', $m))->assertForbidden();
    }

    public function test_the_response_is_no_store(): void
    {
        $this->assertStringContainsString('no-store', (string) $this->page()->headers->get('Cache-Control'));
    }

    public function test_the_route_is_guarded_by_record_funeral_payments_alone_and_the_only_save_route_is_the_guarded_post(): void
    {
        $route = Route::getRoutes()->getByName('funeral.record');
        $this->assertContains('permission:record funeral payments', $route->gatherMiddleware());
        $this->assertNotContains('permission:view funeral', $route->gatherMiddleware());
        $this->assertSame(['GET', 'HEAD'], $route->methods());

        $recordRoutes = collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => str_contains($r->uri(), 'record'))->map(fn ($r) => $r->methods()[0].' '.$r->uri())->sort()->values()->all();
        $this->assertSame(['GET funeral/record', 'POST funeral/record'], $recordRoutes);      // the one save route; no PUT or DELETE
        $store = Route::getRoutes()->getByName('funeral.record.store');
        $this->assertContains('permission:record funeral payments', $store->gatherMiddleware());
        $this->assertNotContains('permission:view funeral', $store->gatherMiddleware());
    }

    // ── finding a member ────────────────────────────────────────────────────

    public function test_with_no_search_it_asks_for_one_and_lists_nobody(): void
    {
        $this->owing();

        $r = $this->page()->assertOk()->assertSee('Find a member');
        $this->assertSame([], $r->viewData('results'));
    }

    public function test_search_by_funeral_number_and_by_name_shows_only_number_name_and_status(): void
    {
        $linked = Member::create(['first_name' => 'Zzama', 'last_name' => 'Churchname', 'phone' => '0241112233']);
        $a = $this->membership(['full_name' => 'Zz Records Name A', 'member_id' => $linked->id, 'funeral_member_no' => 4001, 'phone' => '0249998877']);
        $b = $this->membership(['full_name' => 'Zz Holding Bravo', 'funeral_member_no' => 4002, 'is_active' => false, 'withdrawal_date' => '2026-06-30']);
        $c = $this->membership(['full_name' => 'Zz Holding Charlie', 'funeral_member_no' => 4003, 'is_active' => false]);

        $byNo = $this->page(['q' => '4001'])->assertOk();
        $byNo->assertSee('4001')->assertSee('Zzama Churchname')->assertSee('Active');
        $byNo->assertDontSee('Zz Records Name A');                       // a linked member shows their church name, as the Funeral pages do

        $byName = $this->page(['q' => 'Bravo'])->assertOk();
        $byName->assertSee('Zz Holding Bravo')->assertSee('Withdrawn');

        $this->page(['q' => 'Charlie'])->assertSee('Not active');
        $this->page(['q' => 'Churchname'])->assertSee('4001');
        $this->page(['q' => 'zzama churchname'])->assertSee('4001');

        foreach ([['4001'], ['Bravo'], ['Charlie'], ['Zz']] as [$q]) {
            $this->page(['q' => $q])->assertDontSee('0241112233')->assertDontSee('0249998877')->assertDontSee('024 111 2233')->assertDontSee($linked->member_id);
        }
    }

    public function test_search_shows_at_most_ten_results_in_number_order(): void
    {
        for ($i = 1; $i <= 15; $i++) {
            $this->membership(['full_name' => 'Zz Many '.str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'funeral_member_no' => 5000 + $i]);
        }

        $r = $this->page(['q' => 'Zz Many'])->assertOk();

        $rows = $r->viewData('results');
        $this->assertCount(10, $rows);
        $this->assertSame(range(5001, 5010), array_column($rows, 'no'));
    }

    public function test_search_treats_wildcards_as_plain_text(): void
    {
        $this->owing();

        $this->assertSame([], $this->page(['q' => '%'])->viewData('results'));
        $this->assertSame([], $this->page(['q' => '_'])->viewData('results'));
        $this->assertSame([], $this->page(['q' => "x' OR '1'='1"])->viewData('results'));
    }

    public function test_odd_query_values_do_not_break_it(): void
    {
        $this->page(['q' => ['a'], 'm' => ['b'], 'amount' => ['c'], 'date' => ['d'], 'method' => ['e'], 'preview' => ['f']])->assertOk();
        $this->page(['m' => '99999999999999999999'])->assertOk()->assertSee('not found');
        $this->page(['m' => 'abc'])->assertOk();
        $this->page(['q' => str_repeat('a', 5000)])->assertOk();
    }

    // ── the member and what they owe ────────────────────────────────────────

    public function test_a_member_shows_their_number_name_verdict_unpaid_months_and_paid_through(): void
    {
        $m = $this->owing();
        $this->paidDues($m, '2026-11', '4.00');                       // Nov part-paid

        $r = $this->page(['m' => $m->id])->assertOk();

        $r->assertSee('Zz Record Owing')->assertSee((string) $m->funeral_member_no)->assertSee('In arrears')
            ->assertSee('Oct 2026')->assertSee('Nov 2026')->assertSee('Dec 2026')
            ->assertSee('GH₵ 10.00')->assertSee('GH₵ 4.00')->assertSee('GH₵ 6.00')->assertSee('name="amount"', false);
        $this->assertSame('arrears', $r->viewData('member')['verdict']);
    }

    public function test_paid_through_is_shown_when_there_is_one(): void
    {
        $m = $this->membership(['full_name' => 'Zz Ahead', 'dues_start' => '2026-12']);
        $this->paidDuesRange($m, '2026-12', '2027-03');

        $this->page(['m' => $m->id])->assertSee('Paid through Mar 2027');
    }

    public function test_a_record_only_user_sees_no_link_to_any_funeral_page_and_no_phone_or_member_id(): void
    {
        $church = Member::create(['first_name' => 'Zzama', 'last_name' => 'Phoned', 'phone' => '0241112233']);
        $m = $this->owing(['member_id' => $church->id, 'phone' => '0249998877']);

        $r = $this->page(['m' => $m->id, 'q' => 'Phoned'])->assertOk();

        $html = $r->getContent();
        $this->assertStringNotContainsString(url('/funeral').'/'.$m->id, $html);
        $this->assertStringNotContainsString('href="'.route('funeral.index').'"', $html);
        $this->assertStringNotContainsString('href="'.route('funeral.holding').'"', $html);
        $this->assertStringNotContainsString('0241112233', $html);
        $this->assertStringNotContainsString('0249998877', $html);
        $this->assertStringNotContainsString($church->member_id, $html);
        $this->assertStringNotContainsString('History', $html);
    }

    public function test_the_member_variable_never_carries_a_phone(): void
    {
        $m = $this->owing(['phone' => '0249998877']);

        $member = $this->page(['m' => $m->id])->viewData('member');

        $this->assertStringNotContainsString('0249998877', json_encode($member));
        $this->assertArrayNotHasKey('phone', $member);
    }

    public function test_an_unknown_member_says_so_and_shows_no_form(): void
    {
        $this->page(['m' => 999999])->assertOk()->assertSee('not found')->assertDontSee('name="amount"', false);
    }

    // ── blocked states ──────────────────────────────────────────────────────

    public function test_a_needs_review_member_cannot_be_recorded_and_a_record_only_user_gets_no_fix_link(): void
    {
        $m = $this->owing(['is_active' => false]);

        $r = $this->page(['m' => $m->id, 'amount' => '10', 'preview' => 1])->assertOk();

        $r->assertSee('marked not active and has no date of leaving')->assertDontSee('name="amount"', false)->assertDontSee('Recording is not switched on yet');
        $this->assertNull($r->viewData('preview'));
        $this->assertStringNotContainsString(route('funeral.show', $m), $r->getContent());
    }

    public function test_a_start_needed_member_cannot_be_recorded(): void
    {
        $m = $this->owing(['dues_start' => null]);

        $this->page(['m' => $m->id, 'amount' => '10', 'preview' => 1])->assertOk()
            ->assertSee('no dues start month on record')->assertDontSee('name="amount"', false);
    }

    public function test_the_fix_link_appears_only_for_someone_who_can_manage_and_view_funeral(): void
    {
        $review = $this->owing(['is_active' => false]);
        $start = $this->owing(['dues_start' => null, 'full_name' => 'Zz No Start']);

        foreach ([$review, $start] as $m) {
            $this->page(['m' => $m->id], 'Funeral Officer')->assertSee(route('funeral.show', $m), false);
            $this->page(['m' => $m->id], 'Finance Officer')->assertDontSee(route('funeral.show', $m), false);
            $this->page(['m' => $m->id], 'Super Admin')->assertSee(route('funeral.show', $m), false);
        }
    }

    public function test_a_withdrawn_member_can_be_recorded_only_up_to_the_withdrawal_month(): void
    {
        $m = $this->owing(['dues_start' => '2026-09', 'is_active' => false, 'withdrawal_date' => '2026-11-20']);
        $this->paidDues($m, '2026-09');

        $r = $this->page(['m' => $m->id, 'amount' => '20.01', 'date' => '2027-01-15', 'method' => 'CASH', 'preview' => 1])->assertOk();

        $r->assertSee('Withdrew Nov 2026')->assertSee('up to that month')->assertSee('The most is GH₵ 20.00, which pays up to Nov 2026.');
        $this->assertFalse($r->viewData('preview')['ok']);

        $ok = $this->page(['m' => $m->id, 'amount' => '20.00', 'date' => '2027-01-15', 'method' => 'CASH', 'preview' => 1]);
        $this->assertSame(['2026-10', '2026-11'], array_column($ok->viewData('preview')['lines'], 'period'));
    }

    public function test_a_withdrawn_member_who_is_paid_up_has_nothing_to_record(): void
    {
        $m = $this->owing(['dues_start' => '2026-09', 'is_active' => false, 'withdrawal_date' => '2026-10-20']);
        $this->paidDuesRange($m, '2026-09', '2026-10');

        $this->page(['m' => $m->id, 'amount' => '10', 'preview' => 1])->assertOk()
            ->assertSee('Nothing can be recorded: every month through Oct 2026 is already paid in full.');
    }

    // ── the preview ─────────────────────────────────────────────────────────

    private function previewOf(FuneralMembership $m, string $amount, string $role = 'Finance Officer', array $more = [])
    {
        return $this->page($more + ['m' => $m->id, 'amount' => $amount, 'date' => '2027-01-15', 'method' => 'CASH', 'preview' => 1], $role);
    }

    public function test_the_preview_splits_the_amount_oldest_month_first(): void
    {
        $m = $this->owing();

        $r = $this->previewOf($m, '35.00')->assertOk();

        $p = $r->viewData('preview');
        $this->assertTrue($p['ok']);
        $this->assertSame(['2026-10' => 1000, '2026-11' => 1000, '2026-12' => 1000, '2027-01' => 500], array_column($p['lines'], 'pay_cents', 'period'));
        $r->assertSee('Recording is not switched on yet')->assertSee('GH₵ 35.00')->assertSee('Jan 2027')->assertSee('Part payment');
    }

    public function test_the_preview_counts_recorded_rows_and_ignores_voided_ones(): void
    {
        $m = $this->owing();
        $this->paidDues($m, '2026-10', '10.00', 'COMPLETED', 'recorded');      // a recorded payment counts like an imported one
        $this->paidDues($m, '2026-11', '10.00', 'VOID', 'recorded');           // a voided one does not

        $p = $this->previewOf($m, '20.00')->viewData('preview');

        $this->assertSame(['2026-11' => 1000, '2026-12' => 1000], array_column($p['lines'], 'pay_cents', 'period'));
    }

    public function test_paying_the_whole_arrears_clears_exactly_the_months_the_standing_panel_lists(): void
    {
        $m = $this->owing(['dues_start' => '2025-06']);
        $this->paidDues($m, '2025-08');
        $this->paidDues($m, '2026-01', '3.50');
        $standing = app(\App\Services\Funeral\FuneralStanding::class)->for($m);

        $r = $this->page(['m' => $m->id])->assertOk();
        $suggested = $r->viewData('member')['arrears_amount'];

        $this->assertSame($standing['dues']['arrears_total']['amount'], $suggested);
        $lines = $this->previewOf($m, $suggested)->viewData('preview')['lines'];
        $this->assertSame(array_column($standing['dues']['unpaid'], 'period'), array_column($lines, 'period'));
    }

    public function test_the_page_offers_a_pay_all_arrears_link(): void
    {
        $m = $this->owing();

        $this->page(['m' => $m->id])->assertSee('Pay all arrears: GH₵ 30.00')->assertSee('amount=30.00', false);
    }

    public function test_a_bad_amount_date_or_method_is_explained_and_nothing_is_split(): void
    {
        $m = $this->owing();

        $r = $this->page(['m' => $m->id, 'amount' => '-5', 'date' => '2027-01-16', 'method' => 'CHEQUE', 'preview' => 1])->assertOk();

        $r->assertSee('The amount must be more than zero.')->assertSee('The payment date cannot be in the future.')->assertSee('Choose how it was paid');
        $this->assertSame([], $r->viewData('preview')['lines']);
        $r->assertDontSee('Recording is not switched on yet');
    }

    public function test_an_amount_over_the_limit_shows_the_maximum(): void
    {
        $m = $this->owing();                       // Oct 2026 to Jan 2028 = 16 months

        $this->previewOf($m, '160.01')->assertSee('The most is GH₵ 160.00, which pays up to Jan 2028.');
        $this->assertTrue($this->previewOf($m, '160.00')->viewData('preview')['ok']);
        $this->previewOf($m, '99999999999999999999')->assertOk()->assertSee('The most is GH₵ 160.00');
    }

    public function test_the_date_rules_and_who_may_go_further_back(): void
    {
        Carbon::setTestNow('2027-04-01 10:00:00');
        $m = $this->owing(['dues_start' => '2027-01']);

        // 61 days back: a record-only user is refused, a manager is not.
        $this->previewOf($m, '10', 'Finance Officer', ['date' => '2027-01-30'])->assertSee('cannot be more than 60 days ago');
        $this->previewOf($m, '10', 'Funeral Officer', ['date' => '2027-01-30'])->assertDontSee('cannot be more than 60 days ago');
        $this->previewOf($m, '10', 'Finance Officer', ['date' => '2027-01-31'])->assertDontSee('60 days ago');
        // Nobody goes before the cut-over.
        $this->previewOf($m, '10', 'Funeral Officer', ['date' => '2026-12-31'])->assertSee('Payments can only be recorded from 1 Jan 2027.');
        $this->previewOf($m, '10', 'Super Admin', ['date' => '2026-12-31'])->assertSee('Payments can only be recorded from 1 Jan 2027.');
    }

    public function test_the_date_box_limits_match_the_rules(): void
    {
        Carbon::setTestNow('2027-04-01 10:00:00');
        $m = $this->owing(['dues_start' => '2027-01']);

        $this->page(['m' => $m->id], 'Finance Officer')->assertSee('min="2027-01-31"', false)->assertSee('max="2027-04-01"', false)->assertSee('value="2027-04-01"', false);
        $this->page(['m' => $m->id], 'Funeral Officer')->assertSee('min="2027-01-01"', false);
    }

    public function test_the_form_keeps_what_was_typed_and_offers_the_three_methods(): void
    {
        $m = $this->owing();

        $r = $this->previewOf($m, '12.50', 'Finance Officer', ['method' => 'MOBILE_MONEY', 'notes' => 'Paid at the door'])->assertOk();

        $r->assertSee('value="12.50"', false)->assertSee('Paid at the door')
            ->assertSee('value="CASH"', false)->assertSee('value="MOBILE_MONEY" selected', false)->assertSee('value="BANK_TRANSFER"', false);
    }

    public function test_with_the_switch_off_the_page_offers_no_way_to_save(): void
    {
        $m = $this->owing();

        $html = $this->previewOf($m, '10')->getContent();

        // The only POST form on the page is the layout's own log-out; nothing on this screen posts anywhere.
        preg_match_all('/<form[^>]*>/i', $html, $forms);
        foreach ($forms[0] as $form) {
            if (preg_match('/method="post"/i', $form)) {
                $this->assertStringContainsString('logout', $form);
            }
        }
        $this->assertStringContainsString('Recording is not switched on yet', $html);
        $this->assertStringNotContainsString('Save payment', $html);
        $this->assertStringNotContainsString('name="form_token"', $html);
    }

    public function test_with_the_switch_on_the_valid_preview_offers_a_save_form_and_the_wording_changes(): void
    {
        config(['funeral.recording_enabled' => true]);
        $m = $this->owing();

        $html = $this->previewOf($m, '10')->assertOk()->assertDontSee('Recording is not switched on yet')->assertDontSee('Nothing you enter here is saved')->getContent();

        $this->assertStringContainsString('Save payment', $html);
        $this->assertStringContainsString('action="'.route('funeral.record.store').'"', $html);
        foreach (['m', 'amount', 'date', 'method', 'notes', 'form_token', 'expected', '_token'] as $field) {
            $this->assertStringContainsString('name="'.$field.'"', $html, $field);
        }
        // An invalid preview (no amount) offers no Save button even with the switch on.
        $this->assertStringNotContainsString('Save payment', $this->previewOf($m, '')->getContent());
    }

    // ── safety and cost ─────────────────────────────────────────────────────

    public function test_viewing_and_previewing_write_nothing(): void
    {
        $m = $this->owing();
        $before = $this->counts();
        $finance = $this->as('Finance Officer');
        $this->actingAs($finance)->get(route('funeral.record'));          // warm the permission cache

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($finance)->get(route('funeral.record', ['q' => 'Zz']))->assertOk();
        $this->actingAs($finance)->get(route('funeral.record', ['m' => $m->id]))->assertOk();
        $this->actingAs($finance)->get(route('funeral.record', ['m' => $m->id, 'amount' => '35', 'date' => '2027-01-15', 'method' => 'CASH', 'preview' => 1]))->assertOk();
        $writes = array_values(array_filter(array_column(DB::getQueryLog(), 'query'), fn ($q) => preg_match('/^\s*(insert|update|delete)/i', $q) && ! str_contains($q, '`sessions`')));
        DB::disableQueryLog();

        $this->assertSame([], $writes);
        $this->assertSame($before, $this->counts());
    }

    public function test_the_query_count_is_small_and_does_not_grow_with_the_payment_history_or_the_results(): void
    {
        $m = $this->owing(['dues_start' => '2016-01']);
        $finance = $this->as('Finance Officer');
        $count = function (array $query) use ($finance) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($finance)->get(route('funeral.record', $query))->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        $preview = ['m' => $m->id, 'amount' => '35', 'date' => '2027-01-15', 'method' => 'CASH', 'preview' => 1];
        $count($preview);                                                  // warm-up: the first request loads the permission cache

        $few = $count($preview);
        $fewSearch = $count(['q' => 'Zz']);
        $this->paidDuesRange($m, '2016-01', '2026-03');                    // 123 payment rows
        for ($i = 0; $i < 12; $i++) {
            $this->membership(['full_name' => 'Zz Extra '.$i]);
        }

        $this->assertSame($few, $count($preview));
        // A search is two queries (funeral records, then church members); the second is skipped once ten records fill the list, so it can only shrink.
        $this->assertLessThanOrEqual($fewSearch, $count(['q' => 'Zz']));
        $this->assertLessThanOrEqual(25, $few);
    }
}
