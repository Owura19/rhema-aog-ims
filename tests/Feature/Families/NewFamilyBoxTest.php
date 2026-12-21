<?php

namespace Tests\Feature\Families;

use App\Models\Family;
use App\Models\Member;
use App\Models\MemberChange;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** The "Or start a new family" box on the Add, Edit and Complete profile screens. */
class NewFamilyBoxTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->staff = $this->userWith(['view members', 'create members', 'edit members']);
    }

    private function userWith(array $permissions): User
    {
        $user = User::factory()->create();
        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user;
    }

    private function member(array $more = []): Member
    {
        return Member::create($more + [
            'first_name' => 'Ama', 'last_name' => 'Mensah', 'gender' => 'Female',
            'membership_status' => 'Active', 'member_type' => 'Full Member',
        ]);
    }

    private function add(array $more = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->staff)->post(route('members.store'), $more + [
            'first_name' => 'Yaw', 'last_name' => 'Mensah', 'gender' => 'Male',
            'membership_status' => 'Active', 'member_type' => 'Full Member',
        ]);
    }

    private function complete(Member $member, array $fields, ?array $screenValues = null)
    {
        $screen = $this->actingAs($this->staff)->get(route('members.complete', $member))->assertOk();

        return $this->actingAs($this->staff)->put(route('members.complete.save', $member), $fields + [
            'was' => $screenValues ?? $screen->viewData('values'), 'version' => $screen->viewData('version'),
        ]);
    }

    // ── Add ──────────────────────────────────────────────────────

    public function test_adding_a_member_with_a_new_family_makes_the_family_and_puts_them_in_it(): void
    {
        $this->add(['new_family_name' => '  mensah   family ', 'family_role' => 'Head'])->assertSessionHasNoErrors();

        $member = Member::sole();
        $family = Family::sole();
        $this->assertSame('mensah family', $family->family_name);
        $this->assertSame($this->staff->id, (int) $family->created_by);
        $this->assertSame([$family->id, 'Head'], [(int) $member->family_id, $member->family_role]);
    }

    public function test_the_new_family_wins_over_the_dropdown(): void
    {
        $old = Family::create(['family_name' => 'Old Family']);
        $this->add(['family_id' => (string) $old->id, 'new_family_name' => 'Fresh Family'])->assertSessionHasNoErrors();

        $this->assertSame('Fresh Family', Member::sole()->family->family_name);
        $this->assertSame(2, Family::count());
    }

    public function test_an_empty_box_changes_nothing(): void
    {
        $old = Family::create(['family_name' => 'Old Family']);
        $this->add(['family_id' => (string) $old->id, 'new_family_name' => '   '])->assertSessionHasNoErrors();

        $this->assertSame($old->id, (int) Member::sole()->family_id);
        $this->assertSame(1, Family::count());
    }

    public function test_no_family_is_left_behind_when_the_member_does_not_save(): void
    {
        $this->add(['new_family_name' => 'Ghost Family', 'last_name' => ''])->assertSessionHasErrors('last_name');

        $this->assertSame(0, Family::count());
        $this->assertSame(0, Member::count());
    }

    public function test_a_look_alike_name_warns_and_can_be_confirmed(): void
    {
        Family::create(['family_name' => 'Mensah Family']);

        $this->add(['new_family_name' => 'MENSAH FAMILY'])->assertSessionHasErrors('new_family_name');
        $this->assertSame(0, Member::count());
        $this->assertSame(1, Family::count());

        $this->add(['new_family_name' => 'MENSAH FAMILY', 'confirm_new_family' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(2, Family::count());
        $this->assertSame('MENSAH FAMILY', Member::sole()->family->family_name);
    }

    public function test_the_warning_page_offers_the_create_it_anyway_tick(): void
    {
        Family::create(['family_name' => 'Mensah Family']);

        $this->add(['new_family_name' => 'mensah family']);
        $page = $this->actingAs($this->staff)->get(route('members.create'))->assertOk();
        $page->assertSee('name="new_family_name"', false)->assertSee('Create it anyway');
    }

    public function test_a_name_over_255_characters_is_refused(): void
    {
        $this->add(['new_family_name' => str_repeat('a', 256)])->assertSessionHasErrors('new_family_name');
        $this->assertSame(0, Family::count());
    }

    public function test_someone_who_may_add_members_but_not_edit_them_cannot_make_families(): void
    {
        $clerk = $this->userWith(['view members', 'create members']);

        $this->add(['new_family_name' => 'Sneaky Family'], $clerk)->assertSessionHasErrors('new_family_name');
        $this->assertSame(0, Family::count());

        $this->actingAs($clerk)->get(route('members.create'))->assertOk()->assertDontSee('name="new_family_name"', false);
    }

    // ── Edit ─────────────────────────────────────────────────────

    public function test_editing_a_member_with_a_new_family_moves_them_and_records_it(): void
    {
        $member = $this->member();

        $this->actingAs($this->staff)->put(route('members.update', $member), [
            'first_name' => 'Ama', 'last_name' => 'Mensah', 'new_family_name' => 'Mensah Family', 'family_role' => 'Spouse',
        ])->assertSessionHasNoErrors();

        $this->assertSame('Mensah Family', $member->refresh()->family->family_name);
        $changes = MemberChange::where('member_id', $member->id)->pluck('new_value', 'field')->all();
        $this->assertSame('Mensah Family', $changes['family_id']);
    }

    public function test_the_edit_page_shows_the_box_and_rolls_back_on_a_member_error(): void
    {
        $member = $this->member();
        $this->actingAs($this->staff)->get(route('members.edit', $member))->assertOk()->assertSee('name="new_family_name"', false);

        $this->actingAs($this->staff)->put(route('members.update', $member), [
            'first_name' => '', 'last_name' => 'Mensah', 'new_family_name' => 'Ghost Family',
        ])->assertSessionHasErrors('first_name');
        $this->assertSame(0, Family::count());
    }

    // ── Complete profile ─────────────────────────────────────────

    public function test_complete_profile_creates_the_family_and_saves_only_what_changed(): void
    {
        $member = $this->member();

        $this->complete($member, ['new_family_name' => 'Mensah Family', 'family_role' => 'Child'])->assertSessionHasNoErrors();

        $member->refresh();
        $this->assertSame('Mensah Family', $member->family->family_name);
        $this->assertSame('Child', $member->family_role);
        $this->assertSame('Ama', $member->first_name);
        $changes = MemberChange::where('member_id', $member->id)->pluck('new_value', 'field')->all();
        $this->assertSame(['family_id' => 'Mensah Family', 'family_role' => 'Child'], $changes);
    }

    public function test_complete_profile_makes_no_family_when_someone_else_changed_the_member_first(): void
    {
        $member = $this->member(['phone' => '0200000001']);
        $screen = $this->actingAs($this->staff)->get(route('members.complete', $member))->assertOk();
        $values = $screen->viewData('values');
        $version = $screen->viewData('version');

        $member->update(['phone' => '0200000002']);

        $this->actingAs($this->staff)->put(route('members.complete.save', $member), [
            'new_family_name' => 'Late Family', 'was' => $values, 'version' => $version,
        ])->assertSessionHasErrors('conflict');

        $this->assertSame(0, Family::count());
        $this->assertNull($member->refresh()->family_id);
    }

    public function test_complete_profile_warns_about_a_look_alike_and_accepts_it_when_confirmed(): void
    {
        Family::create(['family_name' => 'Mensah Family']);
        $member = $this->member();

        $this->complete($member, ['new_family_name' => 'mensah family'])->assertSessionHasErrors('new_family_name');
        $this->assertSame(1, Family::count());

        $this->complete($member, ['new_family_name' => 'mensah family', 'confirm_new_family' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(2, Family::count());
    }

    public function test_complete_profile_shows_the_box_and_the_dropdown_picks_up_the_new_family(): void
    {
        $first = $this->member();
        $second = $this->member(['first_name' => 'Kofi']);

        $this->actingAs($this->staff)->get(route('members.complete', $first))->assertOk()->assertSee('name="new_family_name"', false);

        $this->complete($first, ['new_family_name' => 'Fresh Family'])->assertSessionHasNoErrors();

        $page = $this->actingAs($this->staff)->get(route('members.complete', $second))->assertOk();
        $page->assertSee('Fresh Family');
        $this->assertSame('Fresh Family', $page->viewData('families')->first()->family_name);
    }
}
