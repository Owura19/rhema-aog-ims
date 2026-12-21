<?php

namespace Tests\Feature\Families;

use App\Models\Family;
use App\Models\Member;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Family roles are Head, Spouse, Child or Other, and a family has at most one Head. */
class FamilyRoleRulesTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->staff = User::factory()->create();
        foreach (['view members', 'create members', 'edit members'] as $permission) {
            $this->staff->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
    }

    private function member(array $more = []): Member
    {
        return Member::create($more + [
            'first_name' => 'Ama', 'last_name' => 'Mensah', 'gender' => 'Female',
            'membership_status' => 'Active', 'member_type' => 'Full Member',
        ]);
    }

    private function edit(Member $member, array $fields)
    {
        return $this->actingAs($this->staff)->put(route('members.update', $member), $fields + [
            'first_name' => $member->first_name, 'last_name' => $member->last_name,
        ]);
    }

    private function complete(Member $member, array $fields)
    {
        $screen = $this->actingAs($this->staff)->get(route('members.complete', $member))->assertOk();

        return $this->actingAs($this->staff)->put(route('members.complete.save', $member), $fields + [
            'was' => $screen->viewData('values'), 'version' => $screen->viewData('version'),
        ]);
    }

    // ── The four roles ───────────────────────────────────────────

    public function test_only_the_four_roles_are_accepted_on_add_edit_and_complete(): void
    {
        $member = $this->member();

        $this->actingAs($this->staff)->post(route('members.store'), [
            'first_name' => 'Yaw', 'last_name' => 'Mensah', 'gender' => 'Male',
            'membership_status' => 'Active', 'member_type' => 'Full Member', 'family_role' => 'Grandpa',
        ])->assertSessionHasErrors('family_role');
        $this->assertSame(1, Member::count());

        $this->edit($member, ['family_role' => 'Grandpa'])->assertSessionHasErrors('family_role');
        $this->complete($member, ['family_role' => 'Grandpa'])->assertSessionHasErrors('family_role');
        $this->assertNull($member->refresh()->family_role);

        foreach (['Head', 'Spouse', 'Child', 'Other'] as $role) {
            $this->edit($member, ['family_role' => $role])->assertSessionHasNoErrors();
            $this->assertSame($role, $member->refresh()->family_role);
        }
    }

    public function test_a_role_already_stored_is_accepted_unchanged_and_offered_on_the_page(): void
    {
        $member = $this->member(['family_role' => 'Grandparent']);

        $page = $this->actingAs($this->staff)->get(route('members.edit', $member))->assertOk();
        $page->assertSee('value="Grandparent"', false);

        $this->edit($member, ['family_role' => 'Grandparent', 'occupation' => 'Teacher'])->assertSessionHasNoErrors();
        $member->refresh();
        $this->assertSame(['Grandparent', 'Teacher'], [$member->family_role, $member->occupation]);

        // ...but it cannot be given to someone else, and the member can still move to a proper role.
        $other = $this->member(['first_name' => 'Kofi']);
        $this->edit($other, ['family_role' => 'Grandparent'])->assertSessionHasErrors('family_role');
        $this->edit($member, ['family_role' => 'Other'])->assertSessionHasNoErrors();
    }

    public function test_saving_other_details_leaves_an_odd_stored_role_alone_on_complete_profile(): void
    {
        $member = $this->member(['family_role' => 'Grandparent']);

        $this->complete($member, ['occupation' => 'Nurse'])->assertSessionHasNoErrors();
        $member->refresh();
        $this->assertSame(['Grandparent', 'Nurse'], [$member->family_role, $member->occupation]);
    }

    // ── One Head per family ──────────────────────────────────────

    public function test_a_second_head_is_refused_with_a_clear_message_on_add(): void
    {
        $family = Family::create(['family_name' => 'Mensah Family']);
        $this->member(['first_name' => 'Yaw', 'family_id' => $family->id, 'family_role' => 'Head']);

        $this->actingAs($this->staff)->post(route('members.store'), [
            'first_name' => 'Kofi', 'last_name' => 'Mensah', 'gender' => 'Male',
            'membership_status' => 'Active', 'member_type' => 'Full Member',
            'family_id' => (string) $family->id, 'family_role' => 'Head',
        ])->assertSessionHasErrors(['family_role' => 'Yaw Mensah is already the Head of Mensah Family. A family can have only one Head: change their role first, or pick another role here.']);

        $this->assertSame(1, Member::count());
    }

    public function test_a_second_head_is_refused_on_edit_whether_the_role_or_the_family_changes(): void
    {
        $family = Family::create(['family_name' => 'Mensah Family']);
        $head = $this->member(['first_name' => 'Yaw', 'family_id' => $family->id, 'family_role' => 'Head']);
        $spouse = $this->member(['first_name' => 'Efua', 'family_id' => $family->id, 'family_role' => 'Spouse']);
        $outsider = $this->member(['first_name' => 'Kwame', 'family_role' => 'Head']);

        $this->edit($spouse, ['family_id' => (string) $family->id, 'family_role' => 'Head'])->assertSessionHasErrors('family_role');
        $this->assertSame('Spouse', $spouse->refresh()->family_role);

        // Kwame is Head of nothing; moving him into the family keeps the role, so it must be refused.
        $this->edit($outsider, ['family_id' => (string) $family->id, 'family_role' => 'Head'])->assertSessionHasErrors('family_role');
        $this->assertNull($outsider->refresh()->family_id);

        // The Head can be saved again without being blocked by themself.
        $this->edit($head, ['family_id' => (string) $family->id, 'family_role' => 'Head', 'occupation' => 'Farmer'])->assertSessionHasNoErrors();
        $this->assertSame('Farmer', $head->refresh()->occupation);
    }

    public function test_a_second_head_is_refused_on_complete_profile_and_what_was_typed_stays(): void
    {
        $family = Family::create(['family_name' => 'Mensah Family']);
        $this->member(['first_name' => 'Yaw', 'family_id' => $family->id, 'family_role' => 'Head']);
        $other = $this->member(['first_name' => 'Efua']);

        $saved = $this->complete($other, ['family_id' => (string) $family->id, 'family_role' => 'Head', 'occupation' => 'Nurse'])
            ->assertRedirect(route('members.complete', $other));

        $page = $this->get($saved->headers->get('Location'))->assertOk();
        $page->assertSee('already the Head of Mensah Family')->assertSee('value="Nurse"', false);
        $this->assertNull($other->refresh()->family_id);
        $this->assertNull($other->occupation);
    }

    public function test_a_new_family_can_start_with_a_head_and_two_heads_in_old_data_do_not_block_other_saves(): void
    {
        $this->actingAs($this->staff)->post(route('members.store'), [
            'first_name' => 'Yaw', 'last_name' => 'Mensah', 'gender' => 'Male', 'membership_status' => 'Active',
            'member_type' => 'Full Member', 'new_family_name' => 'Mensah Family', 'family_role' => 'Head',
        ])->assertSessionHasNoErrors();

        $family = Family::sole();
        $first = Member::sole();
        // Old data: a second Head that got in before this rule existed.
        $second = $this->member(['first_name' => 'Kofi', 'family_id' => $family->id, 'family_role' => 'Head']);

        $this->edit($second, ['family_id' => (string) $family->id, 'family_role' => 'Head', 'occupation' => 'Driver'])->assertSessionHasNoErrors();
        $this->assertSame('Driver', $second->refresh()->occupation);
        $this->assertSame('Head', $first->refresh()->family_role);
    }

    public function test_a_soft_deleted_head_does_not_count(): void
    {
        $family = Family::create(['family_name' => 'Mensah Family']);
        $gone = $this->member(['first_name' => 'Yaw', 'family_id' => $family->id, 'family_role' => 'Head']);
        $gone->delete();

        $new = $this->member(['first_name' => 'Efua']);
        $this->edit($new, ['family_id' => (string) $family->id, 'family_role' => 'Head'])->assertSessionHasNoErrors();
        $this->assertSame('Head', $new->refresh()->family_role);
    }
}
