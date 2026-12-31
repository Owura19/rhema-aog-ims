<?php

namespace Tests\Feature\Funeral;

use App\Models\FuneralChange;
use App\Models\FuneralMembership;
use App\Models\Member;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The withdraw / reinstate / start-month / levy screens on the funeral membership page. manage funeral only.
 * "Today" is 15 Jan 2027.
 */
class FuneralMembershipScreensTest extends TestCase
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

    private function officer(): User
    {
        return User::factory()->create(['name' => 'Zz Officer'])->assignRole('Funeral Officer');
    }

    private function viewer(): User
    {
        return User::factory()->create()->assignRole('Pastor');   // view funeral only
    }

    private function withdrawnMember(): FuneralMembership
    {
        return $this->membership(['is_active' => false, 'withdrawal_date' => '2026-06-30', 'withdrawal_reason' => 'Moved']);
    }

    private function liabilities(): array
    {
        return DB::table('funeral_levy_liabilities')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    // ── who is allowed ──────────────────────────────────────────────────────

    public function test_only_manage_funeral_holders_can_use_any_of_the_new_routes(): void
    {
        $m = $this->membership();
        $users = ['view only' => $this->viewer(), 'record only' => User::factory()->create()->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('record funeral payments', 'web')), 'no role' => User::factory()->create()];

        foreach ($users as $label => $user) {
            $this->actingAs($user)->post(route('funeral.withdraw', $m), ['date' => '2027-01-10', 'reason' => 'x'])->assertForbidden();
            $this->actingAs($user)->post(route('funeral.reinstate', $m), ['start_choice' => 'keep', 'reason' => 'x'])->assertForbidden();
            $this->actingAs($user)->post(route('funeral.start', $m), ['month' => '2027-01', 'reason' => 'x'])->assertForbidden();
            $this->actingAs($user)->get(route('funeral.levies.preview', $m))->assertForbidden();
            $this->actingAs($user)->post(route('funeral.levies.confirm', $m))->assertForbidden();
        }
        $fresh = $m->fresh();
        $this->assertTrue($fresh->is_active);
        $this->assertSame('2026-01', $fresh->dues_start);
        $this->assertSame(0, FuneralChange::count());
    }

    public function test_the_forms_are_not_shown_to_a_view_only_user(): void
    {
        $m = $this->membership(['is_active' => false]);

        $this->actingAs($this->viewer())->get(route('funeral.show', $m))->assertOk()
            ->assertDontSee('id="withdraw-form"', false)->assertDontSee('id="reinstate-form"', false)->assertDontSee('id="start-form"', false)
            ->assertDontSee('Set date left')->assertDontSee('Actually active');
    }

    // ── which forms show ────────────────────────────────────────────────────

    public function test_an_active_member_shows_withdraw_and_start_but_not_reinstate(): void
    {
        $m = $this->membership();

        $this->actingAs($this->officer())->get(route('funeral.show', $m))->assertOk()
            ->assertSee('id="withdraw-form"', false)->assertSee('id="start-form"', false)->assertDontSee('id="reinstate-form"', false);
    }

    public function test_a_withdrawn_member_shows_reinstate_and_start_but_not_withdraw(): void
    {
        $m = $this->withdrawnMember();

        $this->actingAs($this->officer())->get(route('funeral.show', $m))->assertOk()
            ->assertSee('id="reinstate-form"', false)->assertSee('id="start-form"', false)->assertDontSee('id="withdraw-form"', false);
    }

    public function test_a_needs_review_member_gets_both_forms_and_the_two_buttons_in_the_standing_panel(): void
    {
        $this->paidDues($this->membership(['full_name' => 'Zz Other']), '2027-01', null, 'COMPLETED', 'imported', '2027-01-10');
        $m = $this->membership(['is_active' => false]);

        $r = $this->actingAs($this->officer())->get(route('funeral.show', $m))->assertOk();

        $r->assertSee('id="withdraw-form"', false)->assertSee('id="reinstate-form"', false)
            ->assertSee('Set date left')->assertSee('Actually active')
            ->assertSee('href="#withdraw-form"', false)->assertSee('href="#reinstate-form"', false);
    }

    public function test_the_standing_panel_buttons_only_appear_for_needs_review(): void
    {
        $this->paidDues($this->membership(['full_name' => 'Zz Other']), '2027-01', null, 'COMPLETED', 'imported', '2027-01-10');
        $active = $this->membership();

        $this->actingAs($this->officer())->get(route('funeral.show', $active))->assertOk()->assertDontSee('Actually active');
    }

    // ── withdraw ────────────────────────────────────────────────────────────

    public function test_withdrawing_works_and_is_logged(): void
    {
        $m = $this->membership();

        $this->actingAs($this->officer())->post(route('funeral.withdraw', $m), ['date' => '2027-01-10', 'reason' => 'Moved away'])
            ->assertRedirect(route('funeral.show', $m))->assertSessionHas('success');

        $this->assertFalse($m->fresh()->is_active);
        $c = FuneralChange::where('funeral_membership_id', $m->id)->sole();
        $this->assertSame(['withdraw', 'Moved away', 'Zz Officer'], [$c->source, $c->reason, $c->user_name]);
    }

    public function test_a_bad_withdrawal_shows_the_reason_and_changes_nothing(): void
    {
        $m = $this->membership();

        $this->actingAs($this->officer())->from(route('funeral.show', $m))->post(route('funeral.withdraw', $m), ['date' => '2027-02-01', 'reason' => 'Moved away'])
            ->assertRedirect(route('funeral.show', $m))->assertSessionHas('error')->assertSessionHasInput('reason', 'Moved away');

        $this->assertTrue($m->fresh()->is_active);
        $this->assertSame(0, FuneralChange::count());
    }

    public function test_missing_fields_are_refused_without_a_server_error(): void
    {
        $m = $this->membership();
        $officer = $this->officer();

        $this->actingAs($officer)->post(route('funeral.withdraw', $m), [])->assertRedirect()->assertSessionHas('error');
        $this->actingAs($officer)->post(route('funeral.start', $m), [])->assertRedirect()->assertSessionHas('error');
        $this->actingAs($officer)->post(route('funeral.reinstate', $this->withdrawnMember()), [])->assertRedirect()->assertSessionHas('error');
        $this->actingAs($officer)->post(route('funeral.withdraw', $m), ['date' => ['x'], 'reason' => ['y']])->assertRedirect()->assertSessionHas('error');
    }

    // ── reinstate ───────────────────────────────────────────────────────────

    public function test_reinstating_with_a_new_start_month(): void
    {
        $m = $this->withdrawnMember();

        $this->actingAs($this->officer())->post(route('funeral.reinstate', $m), ['start_choice' => 'new', 'start_month' => '2027-01', 'reason' => 'Came back'])
            ->assertRedirect()->assertSessionHas('success');

        $m = $m->fresh();
        $this->assertTrue($m->is_active);
        $this->assertSame('2027-01', $m->dues_start);
    }

    public function test_reinstating_and_keeping_the_old_start_says_what_that_means(): void
    {
        $m = $this->withdrawnMember();

        $r = $this->actingAs($this->officer())->post(route('funeral.reinstate', $m), ['start_choice' => 'keep', 'reason' => 'Came back']);

        $r->assertSessionHas('success');
        $this->assertSame('2026-01', $m->fresh()->dues_start);
        $this->assertStringContainsString('months since they left will show as owed', session('success'));
    }

    public function test_the_reinstate_form_defaults_to_this_month_and_shows_the_gap_warning(): void
    {
        $m = $this->withdrawnMember();

        $this->actingAs($this->officer())->get(route('funeral.show', $m))->assertOk()
            ->assertSee('value="2027-01"', false)
            ->assertSee('Keeping the old start month (2026-01) means every month since they left will show as owed.');
    }

    /** Which of the two start-month radios is checked on the reinstate form: 'new', 'keep', or null for neither. */
    private function checkedChoice(string $html): ?string
    {
        foreach (['new', 'keep'] as $choice) {
            if (preg_match('/<input type="radio" name="start_choice" value="'.$choice.'" checked/', $html)) {
                return $choice;
            }
        }

        return null;
    }

    private function reinstateForm(FuneralMembership $m): string
    {
        return $this->actingAs($this->officer())->get(route('funeral.show', $m))->assertOk()->getContent();
    }

    public function test_a_withdrawn_member_defaults_to_a_new_start_month_with_the_gap_warning_on_keep(): void
    {
        $html = $this->reinstateForm($this->withdrawnMember());

        $this->assertSame('new', $this->checkedChoice($html));
        $this->assertStringContainsString('value="keep"', $html);
        $this->assertStringContainsString('Keeping the old start month (2026-01) means every month since they left will show as owed.', $html);
        $this->assertStringContainsString('value="2027-01"', $html);
    }

    public function test_a_needs_review_member_with_a_start_defaults_to_keeping_it_and_shows_no_gap_warning(): void
    {
        $m = $this->membership(['is_active' => false, 'dues_start' => '2025-04']);

        $html = $this->reinstateForm($m);

        $this->assertSame('keep', $this->checkedChoice($html));
        $this->assertStringContainsString('Keep the old start month (2025-04)', $html);
        $this->assertStringContainsString('value="new"', $html);                 // the new-month option is still there
        $this->assertStringNotContainsString('since they left', $html);
    }

    public function test_a_needs_review_member_without_a_start_has_only_the_new_month_option_preselected(): void
    {
        $m = $this->membership(['is_active' => false, 'dues_start' => null]);

        $html = $this->reinstateForm($m);

        $this->assertSame('new', $this->checkedChoice($html));
        $this->assertStringNotContainsString('value="keep"', $html);
        $this->assertStringNotContainsString('since they left', $html);
    }

    public function test_a_needs_review_member_with_a_malformed_start_is_treated_as_having_none(): void
    {
        $m = $this->membership(['is_active' => false, 'dues_start' => '2025-13']);

        $html = $this->reinstateForm($m);

        $this->assertSame('new', $this->checkedChoice($html));
        $this->assertStringNotContainsString('value="keep"', $html);
    }

    public function test_submitting_the_needs_review_form_untouched_leaves_the_start_month_alone(): void
    {
        $m = $this->membership(['is_active' => false, 'dues_start' => '2025-04']);

        // What the browser sends with nothing changed: the preselected radio, the month box's own default, and a reason.
        $this->actingAs($this->officer())->post(route('funeral.reinstate', $m), ['start_choice' => 'keep', 'start_month' => '2027-01', 'reason' => 'Still a member'])
            ->assertSessionHas('success');

        $m = $m->fresh();
        $this->assertTrue($m->is_active);
        $this->assertSame('2025-04', $m->dues_start);
        $this->assertSame(['withdrawal'], FuneralChange::where('funeral_membership_id', $m->id)->pluck('field')->all());     // no dues_start row
        $this->assertStringNotContainsString('since they left', session('success'));
        $this->assertStringContainsString('2025-04', session('success'));
    }

    public function test_a_failed_reinstate_restores_what_was_chosen(): void
    {
        $m = $this->membership(['is_active' => false, 'dues_start' => '2025-04']);
        $officer = $this->officer();

        $this->actingAs($officer)->from(route('funeral.show', $m))
            ->post(route('funeral.reinstate', $m), ['start_choice' => 'new', 'start_month' => '2026-12', 'reason' => ''])
            ->assertSessionHas('error');

        $html = $this->actingAs($officer)->get(route('funeral.show', $m))->assertOk()->getContent();
        $this->assertSame('new', $this->checkedChoice($html));
        $this->assertStringContainsString('value="2026-12"', $html);
        $this->assertSame('2025-04', $m->fresh()->dues_start);
    }

    public function test_an_unknown_start_choice_is_refused(): void
    {
        $m = $this->withdrawnMember();

        $this->actingAs($this->officer())->post(route('funeral.reinstate', $m), ['start_choice' => 'whatever', 'reason' => 'x'])->assertSessionHas('error');

        $this->assertFalse($m->fresh()->is_active);
    }

    // ── set the start month, and the levies it brings ───────────────────────

    public function test_setting_a_start_earlier_sends_the_officer_to_the_levy_preview(): void
    {
        $this->event(['date_recorded' => '2026-03-29']);
        $m = $this->membership(['dues_start' => '2026-06']);

        $this->actingAs($this->officer())->post(route('funeral.start', $m), ['month' => '2026-01', 'reason' => 'Book says January'])
            ->assertRedirect(route('funeral.levies.preview', $m))->assertSessionHas('success');

        $this->assertSame('2026-01', $m->fresh()->dues_start);
    }

    public function test_setting_a_start_later_keeps_the_rows_and_says_so(): void
    {
        $e = $this->event(['date_recorded' => '2026-03-29']);
        $m = $this->membership(['dues_start' => '2026-01']);
        $this->owes($m, $e);
        $before = $this->liabilities();

        $r = $this->actingAs($this->officer())->post(route('funeral.start', $m), ['month' => '2026-06', 'reason' => 'Joined later']);

        $r->assertRedirect(route('funeral.show', $m));
        $this->assertStringContainsString('1 levy already on record is kept and still counts.', session('success'));
        $this->assertSame($before, $this->liabilities());
    }

    public function test_an_early_withdrawal_says_how_many_levies_are_kept(): void
    {
        $e1 = $this->event(['date_recorded' => '2026-08-10']);
        $e2 = $this->event(['date_recorded' => '2026-09-10']);
        $m = $this->membership(['dues_start' => '2026-01']);
        $this->owes($m, $e1);
        $this->owes($m, $e2);

        $this->actingAs($this->officer())->post(route('funeral.withdraw', $m), ['date' => '2026-05-01', 'reason' => 'Left early']);

        $this->assertStringContainsString('2 levies already on record are kept and still count.', session('success'));
    }

    public function test_the_start_form_warns_about_kept_levies(): void
    {
        $this->actingAs($this->officer())->get(route('funeral.show', $this->membership()))
            ->assertSee('Levies already on record are kept and still count, even if the new month or date would not have charged them.');
    }

    public function test_the_preview_page_shows_the_numbers_a_confirm_button_and_no_phone(): void
    {
        $this->event(['date_recorded' => '2026-03-29', 'levy_amount' => '10.00']);
        $this->event(['date_recorded' => '2026-04-29', 'levy_amount' => '12.50']);
        $member = Member::create(['first_name' => 'Ama', 'last_name' => 'Phoned', 'phone' => '0241112233']);
        $m = $this->membership(['member_id' => $member->id, 'phone' => '0241112233', 'dues_start' => '2026-01']);
        $before = $this->liabilities();

        $r = $this->actingAs($this->officer())->get(route('funeral.levies.preview', $m))->assertOk();

        $r->assertSee('This adds 2 levies totalling GH₵ 22.50.')->assertSee('Add these levies')
            ->assertDontSee('0241112233')->assertDontSee('024 111 2233')->assertDontSee('233241112233');
        $this->assertSame($before, $this->liabilities());     // viewing writes nothing
        $this->assertSame(0, FuneralChange::count());
        $this->assertTrue(str_contains((string) $r->headers->get('Cache-Control'), 'no-store'));
    }

    public function test_the_preview_page_with_nothing_to_add_says_so(): void
    {
        $this->actingAs($this->officer())->get(route('funeral.levies.preview', $this->membership()))->assertOk()
            ->assertSee('Nothing to add')->assertDontSee('Add these levies');
    }

    public function test_confirming_inserts_only_the_missing_rows(): void
    {
        $e1 = $this->event(['date_recorded' => '2026-03-29']);
        $e2 = $this->event(['date_recorded' => '2026-08-10']);
        $m = $this->membership(['dues_start' => '2026-01']);
        $this->owes($m, $e2);
        $before = $this->liabilities();

        $this->actingAs($this->officer())->post(route('funeral.levies.confirm', $m))->assertRedirect(route('funeral.show', $m))->assertSessionHas('success');

        $after = $this->liabilities();
        $this->assertCount(2, $after);
        $this->assertSame($before, array_slice($after, 0, 1));
        $this->assertSame(1, FuneralChange::where('field', 'levy_liabilities')->count());

        $this->actingAs($this->officer())->post(route('funeral.levies.confirm', $m))->assertRedirect();
        $this->assertSame($after, $this->liabilities());
        $this->assertSame(1, FuneralChange::where('field', 'levy_liabilities')->count());
    }

    public function test_the_membership_page_points_to_levies_that_need_adding(): void
    {
        $this->event(['date_recorded' => '2026-03-29']);
        $m = $this->membership(['dues_start' => '2026-01']);

        $this->actingAs($this->officer())->get(route('funeral.show', $m))->assertOk()
            ->assertSee('1 levy from an earlier funeral is not on record yet.')->assertSee(route('funeral.levies.preview', $m), false);
        $this->actingAs($this->viewer())->get(route('funeral.show', $m))->assertOk()->assertDontSee('is not on record yet');
    }

    // ── history and the member's own page ───────────────────────────────────

    public function test_the_history_table_shows_the_reason(): void
    {
        $m = $this->membership();
        $officer = $this->officer();
        $this->actingAs($officer)->post(route('funeral.withdraw', $m), ['date' => '2027-01-10', 'reason' => 'Moved to Kumasi']);

        $this->actingAs($officer)->get(route('funeral.show', $m))->assertOk()->assertSee('Withdrawn 2027-01-10')->assertSee('Moved to Kumasi')->assertSee('Zz Officer');
    }

    public function test_a_change_shows_in_the_standing_straight_away(): void
    {
        $this->paidDues($this->membership(['full_name' => 'Zz Other']), '2027-01', null, 'COMPLETED', 'imported', '2027-01-10');
        $m = $this->membership(['dues_start' => '2026-11']);       // Nov + Dec unpaid
        $officer = $this->officer();
        $this->actingAs($officer)->get(route('funeral.show', $m))->assertSee('In arrears');

        $this->actingAs($officer)->post(route('funeral.start', $m), ['month' => '2027-01', 'reason' => 'Fix']);

        $this->actingAs($officer)->get(route('funeral.show', $m))->assertDontSee('In arrears')->assertSee('In good standing');
    }

    public function test_new_screens_add_no_queries_that_write_on_a_plain_view(): void
    {
        $m = $this->membership();
        $officer = $this->officer();
        $this->actingAs($officer)->get(route('funeral.show', $m));   // warm the permission cache

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($officer)->get(route('funeral.show', $m))->assertOk();
        $writes = array_filter(array_column(DB::getQueryLog(), 'query'), fn ($q) => preg_match('/^\s*(insert|update|delete)/i', $q) && ! str_contains($q, '`sessions`'));
        DB::disableQueryLog();

        $this->assertSame([], array_values($writes));
    }
}
