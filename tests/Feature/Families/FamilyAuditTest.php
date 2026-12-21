<?php

namespace Tests\Feature\Families;

use App\Models\Family;
use App\Models\FamilyChange;
use App\Models\Member;
use App\Models\MemberChange;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Families created, renamed or deleted, and relationships added or removed, go into the change history. */
class FamilyAuditTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = User::factory()->create(['name' => 'Ama Admin'])->assignRole('Super Admin');
    }

    private function member(string $first): Member
    {
        return Member::create([
            'first_name' => $first, 'last_name' => 'Mensah', 'gender' => 'Male',
            'membership_status' => 'Active', 'member_type' => 'Full Member',
        ]);
    }

    // ── Families ─────────────────────────────────────────────────

    public function test_creating_renaming_and_deleting_a_family_are_recorded_with_who_did_it(): void
    {
        $this->actingAs($this->admin)->post(route('families.store'), ['family_name' => 'Mensah Family'])->assertSessionHasNoErrors();
        $family = Family::sole();

        $this->actingAs($this->admin)->put(route('families.update', $family), ['family_name' => 'Asante Family'])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->delete(route('families.destroy', $family))->assertSessionHasNoErrors();

        $rows = FamilyChange::orderBy('id')->get();
        $this->assertSame(['created', 'renamed', 'deleted'], $rows->pluck('action')->all());
        $this->assertSame([null, 'Mensah Family', 'Asante Family'], $rows->pluck('old_value')->all());
        $this->assertSame(['Mensah Family', 'Asante Family', null], $rows->pluck('new_value')->all());
        $this->assertSame([$family->id], $rows->pluck('family_id')->unique()->values()->all());
        $this->assertSame(['Ama Admin'], $rows->pluck('user_name')->unique()->values()->all());
        $this->assertSame(['Mensah Family', 'Asante Family', 'Asante Family'], $rows->pluck('family_name')->all());
    }

    public function test_a_rename_to_the_same_name_and_a_refused_delete_record_nothing(): void
    {
        $family = Family::create(['family_name' => 'Mensah Family']);
        $this->member('Yaw')->update(['family_id' => $family->id]);

        $this->actingAs($this->admin)->put(route('families.update', $family), ['family_name' => 'Mensah Family']);
        $this->actingAs($this->admin)->delete(route('families.destroy', $family));

        $this->assertSame(0, FamilyChange::count());
        $this->assertTrue($family->fresh() !== null);
    }

    public function test_a_family_made_in_the_new_family_box_is_recorded_as_created(): void
    {
        $this->actingAs($this->admin)->post(route('members.store'), [
            'first_name' => 'Yaw', 'last_name' => 'Mensah', 'gender' => 'Male', 'membership_status' => 'Active',
            'member_type' => 'Full Member', 'new_family_name' => 'Mensah Family',
        ])->assertSessionHasNoErrors();

        $row = FamilyChange::sole();
        $this->assertSame(['created', 'Mensah Family', 'Ama Admin'], [$row->action, $row->new_value, $row->user_name]);
    }

    public function test_a_family_that_is_not_made_leaves_no_history_row(): void
    {
        $this->actingAs($this->admin)->post(route('members.store'), [
            'first_name' => '', 'last_name' => 'Mensah', 'new_family_name' => 'Ghost Family',
        ])->assertSessionHasErrors('first_name');

        $this->assertSame(0, FamilyChange::count());
    }

    public function test_only_super_admin_sees_the_family_history_page(): void
    {
        $this->actingAs($this->admin)->post(route('families.store'), ['family_name' => 'Mensah Family']);

        $this->actingAs($this->admin)->get(route('families.changes'))->assertOk()
            ->assertSee('Mensah Family')->assertSee('Created')->assertSee('Ama Admin');
        $this->actingAs($this->admin)->get(route('families.index'))->assertSee(route('families.changes'), false);

        $pastor = User::factory()->create()->assignRole('Pastor');
        $this->actingAs($pastor)->get(route('families.changes'))->assertForbidden();
        $this->actingAs($pastor)->get(route('families.index'))->assertOk()->assertDontSee(route('families.changes'), false);
    }

    // ── Relationships ────────────────────────────────────────────

    public function test_adding_a_relationship_is_recorded_on_both_members_worded_from_their_side(): void
    {
        $kofi = $this->member('Kofi');
        $yaw = $this->member('Yaw');

        // Yaw is Kofi's parent.
        $this->actingAs($this->admin)->post(route('members.relationships.store', $kofi), ['related_member_id' => $yaw->id, 'type' => 'parent'])
            ->assertSessionHasNoErrors();

        $kofiRow = MemberChange::where('member_id', $kofi->id)->sole();
        $yawRow = MemberChange::where('member_id', $yaw->id)->sole();
        $this->assertSame(['relationship', 'relationships', null, 'Yaw Mensah (Parent)', 'Ama Admin'],
            [$kofiRow->field, $kofiRow->source, $kofiRow->old_value, $kofiRow->new_value, $kofiRow->user_name]);
        $this->assertSame('Kofi Mensah (Child)', $yawRow->new_value);
    }

    public function test_adding_the_same_relationship_again_records_nothing_more(): void
    {
        $kofi = $this->member('Kofi');
        $yaw = $this->member('Yaw');
        $data = ['related_member_id' => $yaw->id, 'type' => 'sibling'];

        $this->actingAs($this->admin)->post(route('members.relationships.store', $kofi), $data);
        $this->actingAs($this->admin)->post(route('members.relationships.store', $kofi), $data);

        $this->assertSame(2, MemberChange::where('field', 'relationship')->count());
    }

    public function test_a_refused_relationship_records_nothing(): void
    {
        $kofi = $this->member('Kofi');

        $this->actingAs($this->admin)->post(route('members.relationships.store', $kofi), ['related_member_id' => $kofi->id, 'type' => 'sibling']);
        $this->actingAs($this->admin)->post(route('members.relationships.store', $kofi), ['related_member_id' => $kofi->id, 'type' => 'cousin']);

        $this->assertSame(0, MemberChange::count());
    }

    public function test_removing_a_relationship_is_recorded_on_both_members(): void
    {
        $kofi = $this->member('Kofi');
        $yaw = $this->member('Yaw');
        $this->actingAs($this->admin)->post(route('members.relationships.store', $kofi), ['related_member_id' => $yaw->id, 'type' => 'parent']);
        MemberChange::query()->delete();

        $this->actingAs($this->admin)->delete(route('members.relationships.destroy', [$kofi, $yaw]))->assertSessionHasNoErrors();

        $this->assertSame('Yaw Mensah (Parent)', MemberChange::where('member_id', $kofi->id)->sole()->old_value);
        $this->assertNull(MemberChange::where('member_id', $kofi->id)->sole()->new_value);
        $this->assertSame('Kofi Mensah (Child)', MemberChange::where('member_id', $yaw->id)->sole()->old_value);

        // Removing what is not there records nothing.
        MemberChange::query()->delete();
        $this->actingAs($this->admin)->delete(route('members.relationships.destroy', [$kofi, $yaw]));
        $this->assertSame(0, MemberChange::count());
    }

    public function test_the_member_history_page_shows_a_readable_label_for_relationships(): void
    {
        $kofi = $this->member('Kofi');
        $yaw = $this->member('Yaw');
        $this->actingAs($this->admin)->post(route('members.relationships.store', $kofi), ['related_member_id' => $yaw->id, 'type' => 'parent']);

        $this->actingAs($this->admin)->get(route('members.changes', $kofi))->assertOk()
            ->assertSee('Family relationship')->assertSee('Yaw Mensah (Parent)')->assertDontSee('>relationship<', false);
    }

    public function test_family_and_role_changes_on_a_member_are_still_recorded(): void
    {
        $family = Family::create(['family_name' => 'Mensah Family']);
        $kofi = $this->member('Kofi');

        $this->actingAs($this->admin)->put(route('members.update', $kofi), [
            'first_name' => 'Kofi', 'last_name' => 'Mensah', 'family_id' => (string) $family->id, 'family_role' => 'Child',
        ])->assertSessionHasNoErrors();

        $this->assertSame(['family_id' => 'Mensah Family', 'family_role' => 'Child'],
            MemberChange::where('member_id', $kofi->id)->pluck('new_value', 'field')->all());
    }
}
