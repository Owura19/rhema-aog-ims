<?php

namespace Tests\Feature\Funeral;

use App\Models\FuneralMembership;
use App\Models\User;
use App\Services\Funeral\FuneralStanding;
use Carbon\Carbon;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * The read-only "Standing" panel on a funeral membership page. "Today" is 15 Jan 2027 in every test.
 * Standing reaches the view as its own variable; nothing is set on the model.
 */
class FuneralStandingPanelTest extends TestCase
{
    use FuneralFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-01-15 10:00:00');
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function user(string ...$permissions): User
    {
        $user = User::factory()->create();
        foreach ($permissions as $p) {
            $user->givePermissionTo(Permission::findOrCreate($p, 'web'));
        }

        return $user;
    }

    private function page(FuneralMembership $m, ?User $user = null)
    {
        return $this->actingAs($user ?? $this->user('view funeral'))->get(route('funeral.show', $m));
    }

    /** Records that run to 10 Jan 2027, so the "records stop" note stays out of the way. */
    private function freshRecords(): void
    {
        $this->paidDues($this->membership(['dues_start' => '2027-01']), '2027-01', null, 'COMPLETED', 'imported', '2027-01-10');
    }

    // ── who sees it ─────────────────────────────────────────────────────────

    public function test_only_view_funeral_holders_reach_the_page_and_the_panel(): void
    {
        $m = $this->membership();

        $this->page($m, $this->user('view funeral'))->assertOk()->assertSee('Standing');
        $this->page($m, $this->user('record funeral payments'))->assertForbidden();
        $this->page($m, $this->user('view members'))->assertForbidden();
    }

    public function test_a_guest_is_sent_to_login(): void
    {
        $this->get(route('funeral.show', $this->membership()))->assertRedirect(route('login'));
    }

    public function test_the_panel_also_shows_for_a_membership_in_the_holding_area(): void
    {
        $this->freshRecords();
        $m = $this->membership(['member_id' => null, 'dues_start' => '2026-11']);

        $this->page($m)->assertOk()->assertSee('In arrears');
    }

    // ── the figures ─────────────────────────────────────────────────────────

    public function test_an_arrears_panel_shows_the_badge_the_caption_and_the_figures(): void
    {
        $this->freshRecords();
        $m = $this->membership(['dues_start' => '2026-11']);

        $this->page($m)->assertOk()
            ->assertSee('In arrears')
            ->assertSee('per records to 10 Jan 2027, as of 15 Jan 2027')
            ->assertSee('Before 2027')->assertSee('From 2027')->assertSee('Total owed')
            ->assertSee('2 months')->assertSee('GH₵ 20.00')
            ->assertSee('Oldest unpaid month: Nov 2026');
    }

    public function test_arrears_are_split_before_and_from_2027(): void
    {
        $this->freshRecords();
        Carbon::setTestNow('2027-03-05 10:00:00');
        $m = $this->membership(['dues_start' => '2026-11']);
        $this->paidDues($m, '2026-11');

        $r = $this->page($m)->assertOk();

        $r->assertSeeInOrder(['Before 2027', '1 month', 'GH₵ 10.00', 'From 2027', '2 months', 'GH₵ 20.00', 'Total owed', '3 months', 'GH₵ 30.00']);
    }

    public function test_the_current_month_says_when_it_falls_due(): void
    {
        $this->freshRecords();
        $m = $this->membership(['dues_start' => '2026-12']);
        $this->paidDues($m, '2026-12');

        $this->page($m)->assertSee('Jan 2027')->assertSee('falls due after 31 Jan 2027')->assertSee('not paid yet');
    }

    public function test_dues_paid_ahead_show_as_paid_through(): void
    {
        $this->freshRecords();
        $m = $this->membership(['dues_start' => '2026-01']);
        $this->paidDuesRange($m, '2026-01', '2027-03');

        $this->page($m)->assertSee('In good standing')->assertSee('Paid through Mar 2027')->assertSee('2 months paid in advance')
            ->assertSee('No unpaid months or levies.')->assertDontSee('Before 2027');
    }

    public function test_unpaid_months_and_levies_are_in_collapsed_lists(): void
    {
        $this->freshRecords();
        $m = $this->membership(['dues_start' => '2026-11']);
        $a = $this->event(['deceased_name' => 'Zz Late Alpha', 'date_recorded' => '2026-03-29']);
        $b = $this->event(['deceased_name' => '<b>Zz Late Beta</b>', 'date_recorded' => '2026-04-02']);
        $this->owes($m, $a);
        $this->owes($m, $b);
        $this->paidLevy($m, $b, '4.00');

        $r = $this->page($m)->assertOk();

        $r->assertSee('<details', false)->assertDontSee('<details open', false)->assertDontSee(' open>', false);
        $r->assertSee('Unpaid months (2)')->assertSee('Nov 2026')->assertSee('Dec 2026');
        $r->assertSee('Unpaid levies (2)')->assertSee('Zz Late Alpha')->assertSee('GH₵ 16.00')->assertSee('GH₵ 6.00');
        $r->assertSee('&lt;b&gt;Zz Late Beta&lt;/b&gt;', false)->assertDontSee('<b>Zz Late Beta</b>', false);
    }

    public function test_a_withdrawn_member_gets_the_withdrawn_line(): void
    {
        $this->freshRecords();
        $m = $this->membership(['dues_start' => '2026-01', 'is_active' => false, 'withdrawal_date' => '2026-04-10']);

        $this->page($m)->assertSee('Withdrew Apr 2026')->assertSee('Arrears are counted up to that month.');
    }

    // ── the states ──────────────────────────────────────────────────────────

    public function test_in_good_standing(): void
    {
        $this->freshRecords();
        $m = $this->membership(['dues_start' => '2026-01']);
        $this->paidDuesRange($m, '2026-01', '2026-12');

        $this->page($m)->assertSee('In good standing')->assertSee('No unpaid months or levies.')->assertDontSee('In arrears');
    }

    public function test_start_month_needed(): void
    {
        $this->freshRecords();
        $m = $this->membership(['dues_start' => null]);

        $this->page($m)->assertSee('Start month needed')
            ->assertSee('No dues start month is on record, so dues cannot be worked out. Nothing is counted for this member.')
            ->assertDontSee('Before 2027')->assertDontSee('In good standing');
    }

    public function test_needs_review(): void
    {
        $this->freshRecords();
        $m = $this->membership(['dues_start' => '2020-01', 'is_active' => false, 'withdrawal_date' => null]);

        $this->page($m)->assertSee('Needs review')
            ->assertSee('Marked not active but no date of leaving. No dues are counted until a withdrawal date is set.')
            ->assertDontSee('Before 2027')->assertDontSee('In good standing');
    }

    public function test_levies_not_calculated_keeps_the_dues_figures_and_says_so(): void
    {
        $this->freshRecords();
        $m = $this->membership(['dues_start' => '2026-01']);
        $this->paidDuesRange($m, '2026-01', '2026-12');
        $this->event();   // an imported event the member qualifies for, with no liability row yet

        $this->page($m)->assertSee('Levies not calculated')
            ->assertSee('Levies have not been calculated for this member yet, so standing cannot be confirmed. Ask the administrator to run the levy backfill.')
            ->assertDontSee('In good standing')->assertDontSee('No unpaid months or levies.');
    }

    public function test_levies_not_calculated_is_also_said_next_to_arrears(): void
    {
        $this->freshRecords();
        $m = $this->membership(['dues_start' => '2026-01']);
        $this->event();

        $this->page($m)->assertSee('In arrears')->assertSee('Levies have not been calculated for this member yet');
    }

    public function test_with_nothing_imported_the_panel_says_so_and_gives_no_verdict(): void
    {
        $m = $this->membership(['dues_start' => '2026-01']);

        $this->page($m)->assertOk()->assertSee('No funeral records have been imported yet')
            ->assertSee('no funeral records imported')
            ->assertDontSee('In arrears')->assertDontSee('In good standing')->assertDontSee('Before 2027');
    }

    // ── stale records ───────────────────────────────────────────────────────

    public function test_the_stale_records_note_shows_when_records_stop_more_than_31_days_before_today(): void
    {
        $m = $this->membership(['dues_start' => '2026-11']);
        $this->paidDues($this->membership(), '2026-10');   // payment date 11 Oct 2026

        $this->page($m)->assertSee('These records stop on 11 Oct 2026, which is more than a month ago. Payments made since then are not counted, so arrears may be overstated.');
    }

    public function test_the_stale_note_boundary_is_31_days(): void
    {
        $m = $this->membership(['dues_start' => '2026-11']);
        $other = $this->membership();
        $this->paidDues($other, '2026-12', null, 'COMPLETED', 'imported', '2026-12-15');   // 31 days before 15 Jan: still fresh
        $this->page($m)->assertDontSee('which is more than a month ago');

        $this->paidDues($other, '2026-11', null, 'VOID', 'imported', '2026-12-10');   // a voided row never moves the date
        $this->page($m)->assertDontSee('which is more than a month ago');

        DB::table('funeral_dues_payments')->where('payment_date', '2026-12-15')->update(['payment_date' => '2026-12-14']);   // 32 days
        $this->page($m)->assertSee('which is more than a month ago');
    }

    // ── what the panel does not carry, and how it is passed ─────────────────

    public function test_the_panel_never_carries_a_phone_number_or_a_name(): void
    {
        $this->freshRecords();
        $m = $this->membership(['full_name' => 'Zz Secretperson', 'phone' => '0241234567', 'dues_start' => '2026-11']);
        $standing = app(FuneralStanding::class)->for($m);

        $html = view('funeral._standing_panel', ['standing' => $standing])->render();

        $this->assertStringContainsString('In arrears', $html);
        $this->assertStringNotContainsString('0241234567', $html);
        $this->assertStringNotContainsString('241234567', $html);
        $this->assertStringNotContainsString('Secretperson', $html);
    }

    public function test_standing_is_a_separate_view_variable_and_the_model_is_untouched(): void
    {
        $this->freshRecords();
        $m = $this->membership(['dues_start' => '2026-11']);

        $r = $this->page($m)->assertOk();

        $this->assertSame('arrears', $r->viewData('standing')['verdict']);
        $shown = $r->viewData('membership');
        $this->assertSame(array_keys(FuneralMembership::find($m->id)->getAttributes()), array_keys($shown->getAttributes()));
        $this->assertArrayNotHasKey('standing', $shown->getAttributes());
        $this->assertFalse($shown->relationLoaded('standing'));
    }

    public function test_the_existing_cards_are_still_on_the_page(): void
    {
        $this->freshRecords();
        $m = $this->membership(['dues_start' => '2026-11']);
        $this->paidDues($m, '2026-11');

        $this->page($m)->assertSee('Dues and levies')->assertSee('Per imported funeral board records')->assertSee('Months paid')->assertSee('History');
    }

    public function test_viewing_the_page_writes_nothing(): void
    {
        $this->freshRecords();
        $m = $this->membership(['dues_start' => '2026-11']);
        $user = $this->user('view funeral');
        DB::enableQueryLog();

        $this->page($m, $user)->assertOk();

        $writes = array_values(array_filter(array_column(DB::getQueryLog(), 'query'), fn ($q) => preg_match('/^\s*(insert|update|delete)/i', $q) && ! str_contains($q, '`sessions`')));
        $this->assertSame([], $writes);
    }
}
