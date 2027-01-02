<?php

namespace Tests\Feature\Funeral;

use App\Models\FuneralChange;
use App\Models\FuneralMembership;
use App\Models\Member;
use App\Models\MemberChange;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Stage 3b: a Funeral Officer (manage funeral) enrols a church member who has no funeral record. GET confirm screen, then POST.
 * "Today" is 15 Jan 2027, so the current month is 2027-01 and the latest allowed start is 2028-01.
 */
class FuneralEnrolTest extends TestCase
{
    use FuneralFixtures;
    use RefreshDatabase;

    private int $churchNo = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-01-15 10:00:00');
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    protected function tearDown(): void
    {
        FuneralMembership::flushEventListeners();
        FuneralChange::flushEventListeners();
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function as(string $role): User
    {
        return User::factory()->create(['name' => 'Zz '.$role])->assignRole($role);
    }

    private function church(array $o = []): Member
    {
        $this->churchNo++;

        return Member::create($o + ['first_name' => 'Zzena', 'last_name' => 'Enrolee'.$this->churchNo, 'membership_status' => 'Active']);
    }

    private function enrol(Member $m, array $o = [], string $role = 'Funeral Officer')
    {
        return $this->actingAs($this->as($role))->post(route('funeral.enrol.store'), $o + ['person' => $m->id, 'start' => '2027-01']);
    }

    private function counts(): array
    {
        return collect(['funeral_memberships', 'funeral_changes', 'member_changes', 'funeral_levy_liabilities', 'funeral_receipts', 'funeral_dues_payments'])
            ->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all();
    }

    // ── the happy path ──────────────────────────────────────────────────────

    public function test_an_officer_enrols_an_unlisted_member_with_the_next_free_number(): void
    {
        $this->membership(['funeral_member_no' => 7001, 'full_name' => 'Zz Old One']);
        $this->membership(['funeral_member_no' => 7005, 'full_name' => 'Zz Old Two']);      // a gap below the highest is not reused
        $m = $this->church(['first_name' => 'Zzena', 'last_name' => 'Newcomer']);
        $officer = $this->as('Funeral Officer');

        $response = $this->actingAs($officer)->post(route('funeral.enrol.store'), ['person' => $m->id, 'start' => '2027-01']);

        $new = FuneralMembership::where('member_id', $m->id)->sole();
        $response->assertRedirect(route('funeral.record', ['m' => $new->id]))->assertSessionHas('success');
        $this->assertSame(7006, $new->funeral_member_no);
        $this->assertSame('Zzena Newcomer', $new->full_name);
        $this->assertTrue($new->is_active);
        $this->assertNull($new->withdrawal_date);
        $this->assertSame('2027-01', $new->dues_start);
        $this->assertSame('2027-01-15', $new->enrolled_date->toDateString());
        $this->assertSame($officer->id, (int) $new->linked_by);
        $this->assertNotNull($new->linked_at);
        $this->assertNull($new->phone);
    }

    public function test_the_first_ever_enrolment_gets_number_one(): void
    {
        $m = $this->church();

        $this->enrol($m)->assertSessionHas('success');

        $this->assertSame(1, FuneralMembership::where('member_id', $m->id)->sole()->funeral_member_no);
    }

    public function test_the_audit_row_and_the_member_history_line_carry_no_name_or_phone(): void
    {
        $m = $this->church(['first_name' => 'Zzena', 'last_name' => 'Audited', 'phone' => '0241112233']);
        $officer = $this->as('Funeral Officer');

        $this->actingAs($officer)->post(route('funeral.enrol.store'), ['person' => $m->id, 'start' => '2026-11']);

        $new = FuneralMembership::where('member_id', $m->id)->sole();
        $audit = FuneralChange::where('funeral_membership_id', $new->id)->where('source', 'enrol')->sole();
        $this->assertSame([$new->id, $m->id, $officer->id, $officer->name, 'enrolment', null], [$audit->funeral_membership_id, $audit->member_id, $audit->user_id, $audit->user_name, $audit->field, $audit->old_value]);
        $this->assertSame('Enrolled as funeral member no. '.$new->funeral_member_no.', dues from 2026-11', $audit->new_value);
        $this->assertStringNotContainsString('Audited', $audit->new_value.$audit->reason);
        $this->assertStringNotContainsString('0241112233', $audit->new_value.$audit->reason);

        $line = MemberChange::where('member_id', $m->id)->sole();
        $this->assertSame(['funeral', 'funeral_membership', null, 'Funeral member no. '.$new->funeral_member_no.' enrolled', $officer->id], [$line->source, $line->field, $line->old_value, $line->new_value, (int) $line->user_id]);
    }

    public function test_enrolling_works_whether_or_not_recording_is_switched_on(): void
    {
        foreach ([false, true] as $on) {
            config(['funeral.recording_enabled' => $on]);
            $this->enrol($this->church())->assertSessionHas('success');
        }
        $this->assertSame(2, FuneralMembership::count());
    }

    public function test_an_enrolled_member_can_be_recorded_straight_away(): void
    {
        config(['funeral.recording_enabled' => true]);
        $m = $this->church();
        $this->enrol($m);
        $new = FuneralMembership::where('member_id', $m->id)->sole();

        $this->actingAs($this->as('Finance Officer'))->get(route('funeral.record', ['m' => $new->id, 'amount' => '10', 'date' => '2027-01-15', 'method' => 'CASH', 'preview' => 1]))
            ->assertOk()->assertSee('Zzena')->assertSee('Save payment');
    }

    // ── which members, which start months ───────────────────────────────────

    public function test_inactive_visitor_and_transferred_members_can_be_enrolled(): void
    {
        foreach (['Inactive', 'Visitor', 'Transferred'] as $status) {
            $this->enrol($this->church(['membership_status' => $status]))->assertSessionHas('success');
        }
        $this->assertSame(3, FuneralMembership::count());
    }

    public function test_a_deceased_member_is_refused(): void
    {
        $m = $this->church(['membership_status' => 'Deceased']);
        $before = $this->counts();

        $this->enrol($m)->assertSessionHas('error');

        $this->assertSame($before, $this->counts());
    }

    public function test_a_deleted_or_unknown_member_is_not_found(): void
    {
        $m = $this->church();
        $m->delete();
        $before = $this->counts();

        $this->enrol($m)->assertSessionHas('error');
        foreach (['999999', 'abc', '', '1; drop table members'] as $bad) {
            $this->actingAs($this->as('Funeral Officer'))->post(route('funeral.enrol.store'), ['person' => $bad, 'start' => '2027-01'])->assertSessionHas('error');
        }
        $this->actingAs($this->as('Funeral Officer'))->post(route('funeral.enrol.store'), ['person' => ['1'], 'start' => '2027-01'])->assertSessionHas('error');

        $this->assertSame($before, $this->counts());
    }

    public function test_the_start_month_must_be_in_range(): void
    {
        $m = $this->church();
        $before = $this->counts();

        foreach (['1999-12', '2028-02', 'abc', '2027-13', '', '2027-1', '2027-01-01', '2026-00'] as $bad) {
            $this->enrol($m, ['start' => $bad])->assertSessionHas('error');
            $this->assertSame($before, $this->counts(), $bad);
        }
        $this->enrol($m, ['start' => ['2027-01']])->assertSessionHas('error');
        $this->assertSame($before, $this->counts());

        $this->enrol($m, ['start' => '2028-01'])->assertSessionHas('success');           // the latest allowed: current month + 12
        $this->enrol($this->church(), ['start' => '2000-01'])->assertSessionHas('success');   // the earliest
    }

    public function test_a_member_who_already_has_a_funeral_membership_is_refused(): void
    {
        $m = $this->church();
        $this->membership(['funeral_member_no' => 7001, 'member_id' => $m->id]);
        $before = $this->counts();

        $this->enrol($m)->assertSessionHas('error');

        $this->assertSame($before, $this->counts());
    }

    public function test_sending_the_same_enrolment_twice_makes_one_record(): void
    {
        $m = $this->church();
        $officer = $this->as('Funeral Officer');

        $this->actingAs($officer)->post(route('funeral.enrol.store'), ['person' => $m->id, 'start' => '2027-01'])->assertSessionHas('success');
        $after = $this->counts();
        $this->actingAs($officer)->post(route('funeral.enrol.store'), ['person' => $m->id, 'start' => '2027-01'])->assertSessionHas('error');

        $this->assertSame($after, $this->counts());
        $this->assertSame(1, FuneralMembership::where('member_id', $m->id)->count());
    }

    // ── possible duplicates ─────────────────────────────────────────────────

    public function test_an_unlinked_record_with_the_same_name_needs_the_tick(): void
    {
        $this->membership(['funeral_member_no' => 5551, 'full_name' => 'Zzkofi Doublename']);
        $m = $this->church(['first_name' => 'Zzkofi', 'last_name' => 'Doublename']);
        $before = $this->counts();

        $this->enrol($m)->assertSessionHas('error');
        $this->assertStringContainsString('different person', session('error'));
        $this->assertSame($before, $this->counts());

        $this->enrol($m, ['different' => '1'])->assertSessionHas('success');
        $this->assertSame(1, FuneralMembership::where('member_id', $m->id)->count());
    }

    public function test_a_linked_record_with_the_same_name_is_not_a_possible_duplicate(): void
    {
        $other = $this->church(['first_name' => 'Zzkofi', 'last_name' => 'Samename']);
        $this->membership(['funeral_member_no' => 5552, 'full_name' => 'Zzkofi Samename', 'member_id' => $other->id]);
        $twin = $this->church(['first_name' => 'Zzkofi', 'last_name' => 'Samename']);

        $this->enrol($twin)->assertSessionHas('success');
    }

    public function test_the_confirm_screen_lists_possible_duplicates_only_for_someone_who_can_open_the_funeral_page(): void
    {
        $dup = $this->membership(['funeral_member_no' => 5553, 'full_name' => 'Zzabena Lookalike']);
        $m = $this->church(['first_name' => 'Zzabena', 'last_name' => 'Lookalike']);

        $this->actingAs($this->as('Funeral Officer'))->get(route('funeral.enrol.preview', ['person' => $m->id]))->assertOk()
            ->assertSee('I have checked: this is a different person')->assertSee('5553')->assertSee('href="'.route('funeral.show', $dup->id).'"', false);

        $manageOnly = User::factory()->create()->givePermissionTo('manage funeral');
        $page = $this->actingAs($manageOnly)->get(route('funeral.enrol.preview', ['person' => $m->id]))->assertOk()
            ->assertSee('I have checked: this is a different person')->assertDontSee('5553')->assertDontSee('href="'.route('funeral.show', $dup->id).'"', false);
        $this->assertStringNotContainsString('Lookalike</a>', $page->getContent());
    }

    public function test_the_confirm_screen_has_no_tick_when_there_is_no_possible_duplicate(): void
    {
        $m = $this->church();

        $this->actingAs($this->as('Funeral Officer'))->get(route('funeral.enrol.preview', ['person' => $m->id]))->assertOk()->assertDontSee('I have checked');
    }

    // ── levies ──────────────────────────────────────────────────────────────

    public function test_an_earlier_start_that_would_add_levies_goes_to_the_levy_preview_and_adds_none(): void
    {
        $this->event(['levy_amount' => '10.00', 'date_recorded' => '2026-03-29']);
        $m = $this->church();

        $response = $this->enrol($m, ['start' => '2026-01']);

        $new = FuneralMembership::where('member_id', $m->id)->sole();
        $response->assertRedirect(route('funeral.levies.preview', $new->id))->assertSessionHas('success');
        $this->assertSame(0, DB::table('funeral_levy_liabilities')->count());
    }

    public function test_an_earlier_start_with_no_levies_to_add_goes_to_the_record_screen(): void
    {
        $this->event(['levy_amount' => '10.00', 'date_recorded' => '2026-03-29']);
        $m = $this->church();

        $response = $this->enrol($m, ['start' => '2026-06']);          // after that funeral: nothing owed

        $response->assertRedirect(route('funeral.record', ['m' => FuneralMembership::where('member_id', $m->id)->value('id')]));
    }

    public function test_a_start_in_the_current_month_needs_no_levy_step(): void
    {
        $this->event(['levy_amount' => '10.00', 'date_recorded' => '2026-03-29']);
        $m = $this->church();

        $response = $this->enrol($m, ['start' => '2027-01']);

        $response->assertRedirect(route('funeral.record', ['m' => FuneralMembership::where('member_id', $m->id)->value('id')]));
        $this->assertSame(0, DB::table('funeral_levy_liabilities')->count());
    }

    // ── permission ──────────────────────────────────────────────────────────

    public function test_only_manage_funeral_can_enrol(): void
    {
        $m = $this->church();
        $before = $this->counts();

        foreach (['Finance Officer', 'Pastor', 'Office Staff', 'Usher', 'Data Entry'] as $role) {
            $user = $this->as($role);
            $this->actingAs($user)->post(route('funeral.enrol.store'), ['person' => $m->id, 'start' => '2027-01'])->assertForbidden();
            $this->actingAs($user)->get(route('funeral.enrol.preview', ['person' => $m->id]))->assertForbidden();
        }
        $this->actingAs(User::factory()->create())->post(route('funeral.enrol.store'), ['person' => $m->id, 'start' => '2027-01'])->assertForbidden();
        $this->assertSame($before, $this->counts());
    }

    public function test_guests_go_to_login(): void
    {
        $this->post(route('funeral.enrol.store'), [])->assertRedirect(route('login'));
        $this->get(route('funeral.enrol.preview'))->assertRedirect(route('login'));
    }

    public function test_super_admin_and_funeral_officer_hold_both_permissions(): void
    {
        foreach (['Super Admin', 'Funeral Officer'] as $role) {
            $user = $this->as($role);
            $this->assertTrue($user->can('manage funeral'), $role);
            $this->assertTrue($user->can('record funeral payments'), $role);
        }
    }

    public function test_the_routes_are_no_store_and_guarded_by_manage_funeral(): void
    {
        foreach (['funeral.enrol.preview', 'funeral.enrol.store'] as $name) {
            $middleware = \Illuminate\Support\Facades\Route::getRoutes()->getByName($name)->gatherMiddleware();
            $this->assertContains('permission:manage funeral', $middleware, $name);
            $this->assertContains('no-store', $middleware, $name);
            $this->assertContains('auth', $middleware, $name);
        }
    }

    // ── the confirm screen ──────────────────────────────────────────────────

    public function test_the_confirm_screen_shows_the_person_the_next_number_and_the_default_start_and_writes_nothing(): void
    {
        $this->membership(['funeral_member_no' => 7005, 'full_name' => 'Zz Existing']);
        $m = $this->church(['first_name' => 'Zzena', 'last_name' => 'Visitorish', 'membership_status' => 'Visitor', 'phone' => '0241112233']);
        $before = $this->counts();

        $page = $this->actingAs($this->as('Funeral Officer'))->get(route('funeral.enrol.preview', ['person' => $m->id]))->assertOk();

        $page->assertSee('Zzena Visitorish')->assertSee('Visitor')->assertSee('7006')->assertSee('value="2027-01"', false)
            ->assertSee('min="2000-01"', false)->assertSee('max="2028-01"', false)->assertDontSee('0241112233')->assertDontSee($m->member_id);
        $this->assertSame($before, $this->counts());
    }

    public function test_the_confirm_screen_for_a_member_who_already_has_a_record_goes_to_the_record_screen(): void
    {
        $m = $this->church();
        $existing = $this->membership(['funeral_member_no' => 7001, 'member_id' => $m->id]);

        $this->actingAs($this->as('Funeral Officer'))->get(route('funeral.enrol.preview', ['person' => $m->id]))->assertRedirect(route('funeral.record', ['m' => $existing->id]));
    }

    public function test_the_confirm_screen_refuses_a_deceased_or_missing_member(): void
    {
        $dead = $this->church(['membership_status' => 'Deceased']);
        $officer = $this->as('Funeral Officer');

        $this->actingAs($officer)->get(route('funeral.enrol.preview', ['person' => $dead->id]))->assertRedirect()->assertSessionHas('error');
        $this->actingAs($officer)->get(route('funeral.enrol.preview', ['person' => '999999']))->assertRedirect()->assertSessionHas('error');
        $this->actingAs($officer)->get(route('funeral.enrol.preview'))->assertRedirect()->assertSessionHas('error');
    }

    public function test_a_refusal_goes_back_to_the_confirm_screen_with_what_was_typed(): void
    {
        $m = $this->church();

        $response = $this->enrol($m, ['start' => '2030-01']);

        $response->assertRedirect(route('funeral.enrol.preview', ['person' => $m->id, 'start' => '2030-01']))->assertSessionHas('error');
    }

    // ── the number race and atomicity ───────────────────────────────────────

    public function test_a_number_taken_by_someone_else_in_between_is_retried(): void
    {
        $m = $this->church();
        $fired = 0;
        FuneralMembership::creating(function (FuneralMembership $row) use (&$fired) {
            if ($fired++ === 0) {       // a rival row takes the number this insert was about to use
                DB::table('funeral_memberships')->insert(['funeral_member_no' => $row->funeral_member_no, 'full_name' => 'Zz Rival', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        $this->enrol($m)->assertSessionHas('success');

        $this->assertGreaterThanOrEqual(2, $fired);
        $numbers = DB::table('funeral_memberships')->pluck('funeral_member_no')->all();
        $this->assertSame($numbers, array_values(array_unique($numbers)));
        $this->assertSame(1, FuneralMembership::where('member_id', $m->id)->count());
    }

    public function test_the_member_row_and_the_numbers_are_read_under_a_lock(): void
    {
        $m = $this->church();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->enrol($m)->assertSessionHas('success');
        $sql = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $memberLock = $numberLock = $insert = null;
        foreach ($sql as $i => $q) {
            if ($memberLock === null && preg_match('/from `members`.*for update/is', $q)) {
                $memberLock = $i;
            }
            if ($numberLock === null && preg_match('/max\(`funeral_member_no`\).*for update/is', $q)) {
                $numberLock = $i;
            }
            if ($insert === null && preg_match('/^\s*insert into `funeral_memberships`/i', $q)) {
                $insert = $i;
            }
        }
        $this->assertNotNull($memberLock, 'the members row is not locked');
        $this->assertNotNull($numberLock, 'the highest number is not read under a lock');
        $this->assertNotNull($insert);
        $this->assertLessThan($numberLock, $memberLock);
        $this->assertLessThan($insert, $numberLock);
    }

    public function test_a_failure_part_way_leaves_nothing_behind(): void
    {
        $m = $this->church();
        $before = $this->counts();
        FuneralChange::creating(fn () => throw new \RuntimeException('forced failure after the membership row'));

        $response = $this->enrol($m);

        $response->assertRedirect()->assertSessionHas('error');
        $this->assertSame($before, $this->counts());
        FuneralChange::flushEventListeners();

        $this->enrol($m)->assertSessionHas('success');       // and it works once the fault is gone
        $this->assertSame(1, FuneralMembership::where('member_id', $m->id)->count());
    }
}
