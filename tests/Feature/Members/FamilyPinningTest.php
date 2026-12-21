<?php

namespace Tests\Feature\Members;

use App\Models\Family;
use App\Models\Member;
use App\Models\MemberChange;
use App\Models\MemberRelationship;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * How a member's family fields and family relationships behaved before "families" got screens of
 * their own. Written against the unchanged code; these must keep passing without edits.
 */
class FamilyPinningTest extends TestCase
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
        return $this->actingAs($this->staff)
            ->put(route('members.update', $member), $fields + ['first_name' => $member->first_name, 'last_name' => $member->last_name]);
    }

    // ── The family fields on the add, edit and complete-profile screens ──────

    public function test_a_member_can_be_added_into_a_family_with_a_role(): void
    {
        $family = Family::create(['family_name' => 'Mensah Family']);

        $this->actingAs($this->staff)->post(route('members.store'), [
            'first_name' => 'Yaw', 'last_name' => 'Mensah', 'gender' => 'Male',
            'membership_status' => 'Active', 'member_type' => 'Full Member',
            'family_id' => (string) $family->id, 'family_role' => 'Head',
        ])->assertSessionHasNoErrors();

        $member = Member::sole();
        $this->assertSame([$family->id, 'Head'], [(int) $member->family_id, $member->family_role]);
        $this->assertSame($family->id, $member->family->id);
    }

    public function test_a_family_that_does_not_exist_is_a_form_error_on_add_and_edit(): void
    {
        $member = $this->member();

        $this->actingAs($this->staff)->post(route('members.store'), [
            'first_name' => 'Yaw', 'last_name' => 'Mensah', 'gender' => 'Male',
            'membership_status' => 'Active', 'member_type' => 'Full Member', 'family_id' => '999',
        ])->assertSessionHasErrors('family_id');
        $this->edit($member, ['family_id' => '999'])->assertSessionHasErrors('family_id');

        $this->assertSame(0, Member::where('first_name', 'Yaw')->count());
        $this->assertNull($member->refresh()->family_id);
    }

    public function test_the_edit_page_moves_a_member_between_families_and_clears_it(): void
    {
        $one = Family::create(['family_name' => 'One Family']);
        $two = Family::create(['family_name' => 'Two Family']);
        $member = $this->member(['family_id' => $one->id, 'family_role' => 'Child']);

        $this->edit($member, ['family_id' => (string) $two->id, 'family_role' => 'Spouse'])->assertSessionHasNoErrors();
        $this->assertSame([$two->id, 'Spouse'], [(int) $member->refresh()->family_id, $member->family_role]);

        $this->edit($member, ['family_id' => '', 'family_role' => ''])->assertSessionHasNoErrors();
        $this->assertSame([null, null], [$member->refresh()->family_id, $member->family_role]);
    }

    public function test_the_edit_page_lists_the_families_and_the_four_roles(): void
    {
        $family = Family::create(['family_name' => 'Owusu Family']);
        $member = $this->member(['family_id' => $family->id, 'family_role' => 'Spouse']);

        $page = $this->actingAs($this->staff)->get(route('members.edit', $member))->assertOk();
        $html = $page->getContent();

        $this->assertMatchesRegularExpression('/<option value="' . $family->id . '"\s+selected>Owusu Family</', $html);
        $this->assertMatchesRegularExpression('/<option value="Spouse"\s+selected>Spouse</', $html);
        foreach (['Head', 'Spouse', 'Child', 'Other'] as $role) {
            $page->assertSee("value=\"{$role}\"", false);
        }
    }

    public function test_the_complete_profile_screen_changes_the_family_and_the_change_is_recorded(): void
    {
        $family = Family::create(['family_name' => 'Boateng Family']);
        $member = $this->member();

        $screen = $this->actingAs($this->staff)->get(route('members.complete', $member))->assertOk();
        $screen->assertSee('Boateng Family');
        $values = $screen->viewData('values');

        $this->actingAs($this->staff)->put(route('members.complete.save', $member), [
            'family_id' => (string) $family->id, 'family_role' => 'Child',
            'was' => $values, 'version' => $screen->viewData('version'),
        ])->assertSessionHasNoErrors();

        $this->assertSame([$family->id, 'Child'], [(int) $member->refresh()->family_id, $member->family_role]);
        $changes = MemberChange::where('member_id', $member->id)->pluck('new_value', 'field')->all();
        $this->assertSame(['family_id' => 'Boateng Family', 'family_role' => 'Child'], $changes);
    }

    // ── The profile page ─────────────────────────────────────────

    public function test_the_profile_shows_the_family_card_only_when_there_is_a_family(): void
    {
        $family = Family::create(['family_name' => 'Asante Family']);
        $in = $this->member(['family_id' => $family->id, 'family_role' => 'Head']);
        $out = $this->member(['first_name' => 'Kofi']);

        $this->actingAs($this->staff)->get(route('members.show', $in))->assertOk()
            ->assertSee('Asante Family')->assertSee('Role in Family')->assertSee('Head');
        $this->actingAs($this->staff)->get(route('members.show', $out))->assertOk()
            ->assertDontSee('Role in Family')->assertDontSee('Asante Family');
    }

    // ── Relationships between members ────────────────────────────

    private function relate(Member $member, Member $related, string $type, ?string $label = null)
    {
        return $this->actingAs($this->staff)->post(route('members.relationships.store', $member), [
            'related_member_id' => (string) $related->id, 'type' => $type, 'label' => $label,
        ]);
    }

    /** @return list<array{0: int, 1: int, 2: string}> */
    private function links(): array
    {
        return MemberRelationship::orderBy('id')->get()->map(fn ($r) => [$r->member_id, $r->related_member_id, $r->type])->all();
    }

    public function test_adding_a_relationship_saves_both_directions_with_the_inverse_type(): void
    {
        $a = $this->member();
        $b = $this->member(['first_name' => 'Kofi', 'gender' => 'Male']);

        $this->relate($a, $b, 'parent')->assertSessionHas('success', 'Relationship added.');
        $this->assertSame([[$a->id, $b->id, 'parent'], [$b->id, $a->id, 'child']], $this->links());

        MemberRelationship::query()->delete();
        $this->relate($a, $b, 'spouse');
        $this->assertSame([[$a->id, $b->id, 'spouse'], [$b->id, $a->id, 'spouse']], $this->links());

        MemberRelationship::query()->delete();
        $this->relate($a, $b, 'guardian');
        $this->assertSame([[$a->id, $b->id, 'guardian'], [$b->id, $a->id, 'other']], $this->links());
    }

    public function test_adding_the_same_relationship_twice_does_not_duplicate_it(): void
    {
        $a = $this->member();
        $b = $this->member(['first_name' => 'Kofi']);

        $this->relate($a, $b, 'sibling');
        $this->relate($a, $b, 'sibling');

        $this->assertCount(2, $this->links());
    }

    public function test_a_bad_type_or_a_missing_member_is_refused_and_so_is_relating_a_member_to_themselves(): void
    {
        $a = $this->member();
        $b = $this->member(['first_name' => 'Kofi']);

        $this->relate($a, $b, 'cousin')->assertSessionHasErrors('type');
        $this->actingAs($this->staff)->post(route('members.relationships.store', $a), ['type' => 'spouse'])->assertSessionHasErrors('related_member_id');
        $this->relate($a, $a, 'spouse')->assertSessionHas('error', 'A member cannot be related to themselves.');

        $this->assertSame([], $this->links());
    }

    public function test_removing_a_relationship_removes_both_directions(): void
    {
        $a = $this->member();
        $b = $this->member(['first_name' => 'Kofi']);
        $c = $this->member(['first_name' => 'Esi']);
        $this->relate($a, $b, 'spouse');
        $this->relate($a, $c, 'child');

        $this->actingAs($this->staff)->delete(route('members.relationships.destroy', [$a, $b]))
            ->assertSessionHas('success', 'Relationship removed.');

        $this->assertSame([[$a->id, $c->id, 'child'], [$c->id, $a->id, 'parent']], $this->links());
    }

    public function test_relationships_need_edit_members_and_show_on_the_profile(): void
    {
        $a = $this->member();
        $b = $this->member(['first_name' => 'Kofi']);
        $this->relate($a, $b, 'spouse');

        $viewer = User::factory()->create();
        $viewer->givePermissionTo('view members');
        $this->actingAs($viewer)->post(route('members.relationships.store', $a), ['related_member_id' => $b->id, 'type' => 'sibling'])->assertForbidden();
        $this->actingAs($viewer)->delete(route('members.relationships.destroy', [$a, $b]))->assertForbidden();
        $this->assertCount(2, $this->links());

        $this->actingAs($viewer)->get(route('members.show', $a))->assertOk()
            ->assertSee('Family Relationships')->assertSee('Kofi Mensah')->assertSee('Spouse');
    }
}
