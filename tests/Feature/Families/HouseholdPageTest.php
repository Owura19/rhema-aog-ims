<?php

namespace Tests\Feature\Families;

use App\Models\Family;
use App\Models\Member;
use App\Models\User;
use App\Support\Families\Household;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** The household page: head, spouse, children, others; under-18s by name only. */
class HouseholdPageTest extends TestCase
{
    use RefreshDatabase;

    private Family $family;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->family = Family::create(['family_name' => 'Mensah Family']);
    }

    private function person(string $first, string $role, ?string $dob = null, array $more = []): Member
    {
        return Member::create($more + [
            'first_name' => $first, 'last_name' => 'Mensah', 'gender' => 'Male', 'membership_status' => 'Active',
            'member_type' => 'Full Member', 'family_id' => $this->family->id, 'family_role' => $role, 'date_of_birth' => $dob,
        ]);
    }

    private function userWith(array $permissions): User
    {
        $user = User::factory()->create();
        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user;
    }

    private function page(User $user)
    {
        return $this->actingAs($user)->get(route('families.household', $this->family));
    }

    // ── Who may open it ──────────────────────────────────────────

    public function test_pastor_super_admin_and_anyone_who_can_edit_members_may_open_it(): void
    {
        foreach (['Pastor', 'Super Admin', 'Data Entry', 'Office Staff'] as $role) {
            $this->page(User::factory()->create()->assignRole($role))->assertOk();
        }
    }

    public function test_someone_with_only_view_members_gets_the_forbidden_page(): void
    {
        $this->page($this->userWith(['view members']))->assertForbidden();
    }

    public function test_every_role_that_may_edit_members_may_open_it(): void
    {
        foreach (\Spatie\Permission\Models\Role::where('guard_name', 'web')->get() as $role) {
            $user = User::factory()->create()->assignRole($role);
            $this->assertSame($user->can('edit members') || $role->name === 'Pastor', $user->can('view families'), $role->name);
        }
    }

    // ── The layout ───────────────────────────────────────────────

    public function test_members_are_grouped_into_head_spouse_children_and_others(): void
    {
        $this->person('Yaw', 'Head', '1980-01-01');
        $this->person('Efua', 'Spouse', '1982-01-01');
        $this->person('Kofi', 'Child', '2010-01-01');
        $this->person('Esi', 'Other', '1950-01-01');
        $this->person('Adwoa', 'Grandparent', '1948-01-01');   // an old odd role lands under Others
        $this->person('Kwame', '', '1990-01-01');                // no role lands under Others

        $groups = Household::groups($this->family);
        $names = fn (string $key) => $groups[$key]->pluck('first_name')->all();
        $this->assertSame(['Yaw'], $names('Head'));
        $this->assertSame(['Efua'], $names('Spouse'));
        $this->assertSame(['Kofi'], $names('Child'));
        $this->assertSame(['Adwoa', 'Esi', 'Kwame'], $names('Other'));

        $this->page(User::factory()->create()->assignRole('Pastor'))
            ->assertSeeInOrder(['Head', 'Yaw Mensah', 'Spouse', 'Efua Mensah', 'Children', 'Kofi Mensah', 'Others', 'Adwoa Mensah'])
            ->assertDontSee('Nobody is in this family yet');
    }

    public function test_an_empty_family_says_so(): void
    {
        $this->page(User::factory()->create()->assignRole('Pastor'))->assertOk()->assertSee('Nobody is in this family yet');
    }

    // ── Under 18 ─────────────────────────────────────────────────

    public function test_the_under_18_rule(): void
    {
        $this->assertTrue(Household::isUnder18($this->person('A', 'Child', now()->subYears(17)->toDateString())));
        $this->assertFalse(Household::isUnder18($this->person('B', 'Child', now()->subYears(18)->toDateString())));
        $this->assertFalse(Household::isUnder18($this->person('C', 'Child', now()->subYears(40)->toDateString())));   // a grown-up child
        $this->assertTrue(Household::isUnder18($this->person('D', 'Other', now()->subYears(5)->toDateString())));     // a minor in any role
        $this->assertTrue(Household::isUnder18($this->person('E', 'Child', null)));                                   // no date of birth, role Child
        $this->assertFalse(Household::isUnder18($this->person('F', 'Spouse', null)));
        $this->assertFalse(Household::isUnder18($this->person('G', 'Head', null)));
    }

    public function test_under_18s_show_by_name_only_but_adults_get_a_photo_and_a_link(): void
    {
        $adult = $this->person('Yaw', 'Head', '1980-01-01', ['photo' => 'member-photos/2026/yaw.jpg', 'phone' => '0244111222']);
        $kid = $this->person('Kofi', 'Child', now()->subYears(9)->toDateString(), ['photo' => 'member-photos/2026/kofi.jpg', 'phone' => '0244333444', 'email' => 'kofi@example.com']);
        $noDob = $this->person('Esi', 'Child', null, ['photo' => 'member-photos/2026/esi.jpg']);
        $teen = $this->person('Kwesi', 'Other', now()->subYears(16)->toDateString(), ['photo' => 'member-photos/2026/kwesi.jpg']);

        $page = $this->page(User::factory()->create()->assignRole('Pastor'))->assertOk();
        $page->assertSee('Yaw Mensah')->assertSee("/members/{$adult->id}/photo/thumb", false)->assertSee(route('members.show', $adult), false);

        foreach ([$kid, $noDob, $teen] as $minor) {
            $page->assertSee($minor->full_name)
                ->assertDontSee("/members/{$minor->id}/photo", false)
                ->assertDontSee(route('members.show', $minor), false);
        }
        $page->assertDontSee('0244111222')->assertDontSee('0244333444')->assertDontSee('kofi@example.com')
            ->assertDontSee('1980')->assertDontSee(now()->subYears(9)->format('Y'));
    }

    public function test_the_photo_needs_view_members_like_the_attendance_lists(): void
    {
        $adult = $this->person('Yaw', 'Head', '1980-01-01', ['photo' => 'member-photos/2026/yaw.jpg']);
        $photo = "/members/{$adult->id}/photo/thumb";

        $this->page($this->userWith(['view families', 'view members']))->assertOk()->assertSee($photo, false);
        $page = $this->page($this->userWith(['view families']))->assertOk()->assertSee('Yaw Mensah')->assertDontSee($photo, false);
        $page->assertDontSee(route('members.show', $adult), false);
    }

    public function test_a_soft_deleted_member_is_not_listed(): void
    {
        $this->person('Yaw', 'Head', '1980-01-01')->delete();

        $this->page(User::factory()->create()->assignRole('Pastor'))->assertDontSee('Yaw Mensah')->assertSee('Nobody is in this family yet');
    }

    // ── The links ────────────────────────────────────────────────

    public function test_the_household_is_linked_from_the_families_list_the_family_page_and_the_profile(): void
    {
        $member = $this->person('Yaw', 'Head', '1980-01-01');
        $pastor = User::factory()->create()->assignRole('Pastor');
        $link = route('families.household', $this->family);

        $this->actingAs($pastor)->get(route('families.index'))->assertSee($link, false);
        $this->actingAs($pastor)->get(route('families.show', $this->family))->assertSee($link, false);

        $reader = $this->userWith(['view members']);   // may see the profile but not the household
        $this->actingAs($reader)->get(route('members.show', $member))->assertOk()->assertSee('Mensah Family')->assertDontSee($link, false);
        $this->actingAs($this->userWith(['view members', 'view families']))->get(route('members.show', $member))->assertSee($link, false);
    }
}
