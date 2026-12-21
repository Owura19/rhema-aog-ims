<?php

namespace Tests\Feature\Families;

use App\Models\Family;
use App\Models\Member;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The Families screen: list, create, rename, view and delete (only when empty). */
class FamilyScreenTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
    }

    private function as(string $role): static
    {
        return $this->actingAs(User::factory()->create()->assignRole($role));
    }

    private function family(string $name, array $members = []): Family
    {
        $family = Family::create(['family_name' => $name]);
        foreach ($members as $first => $role) {
            Member::create([
                'first_name' => $first, 'last_name' => 'Mensah', 'membership_status' => 'Active',
                'family_id' => $family->id, 'family_role' => $role,
            ]);
        }

        return $family;
    }

    public static function roles(): array
    {
        // role => [may view, may create and rename, may delete]
        return [
            'Super Admin'    => ['Super Admin', true, true, true],
            'Pastor'         => ['Pastor', true, false, false],
            'Office Staff'   => ['Office Staff', true, true, false],
            'Data Entry'     => ['Data Entry', true, true, false],
            'HOD'            => ['HOD', false, false, false],
            'Usher'          => ['Usher', false, false, false],
            'Pledge Officer' => ['Pledge Officer', false, false, false],
            'Member'         => ['Member', false, false, false],
        ];
    }

    #[DataProvider('roles')]
    public function test_who_may_view_create_rename_and_delete(string $role, bool $view, bool $edit, bool $delete): void
    {
        $family = $this->family('Mensah Family');

        $list = $this->as($role)->get(route('families.index'));
        $show = $this->as($role)->get(route('families.show', $family));
        $this->assertSame($view, $list->getStatusCode() === 200, "{$role} list");
        $this->assertSame($view, $show->getStatusCode() === 200, "{$role} show");
        if (! $view) {
            $list->assertForbidden();
        }

        $create = $this->as($role)->post(route('families.store'), ['family_name' => 'New Family']);
        $rename = $this->as($role)->put(route('families.update', $family), ['family_name' => 'Renamed Family']);
        $this->assertSame($edit, $create->getStatusCode() !== 403, "{$role} create");
        $this->assertSame($edit, $rename->getStatusCode() !== 403, "{$role} rename");

        $empty = $this->family('Empty Family');
        $remove = $this->as($role)->delete(route('families.destroy', $empty));
        $this->assertSame($delete, $remove->getStatusCode() !== 403, "{$role} delete");
        $this->assertSame(! $delete, Family::whereKey($empty->id)->exists(), "{$role} delete took effect");
    }

    public function test_the_buttons_follow_the_permissions(): void
    {
        $family = $this->family('Mensah Family');

        $this->as('Pastor')->get(route('families.index'))->assertOk()->assertDontSee('Create family');
        $this->as('Pastor')->get(route('families.show', $family))->assertOk()->assertDontSee('Rename')->assertDontSee('Delete this family');
        $this->as('Office Staff')->get(route('families.show', $family))->assertSee('Rename')->assertDontSee('Delete');
        $this->as('Super Admin')->get(route('families.show', $family))->assertSee('Rename')->assertSee('Delete this family');
        $this->as('Office Staff')->get(route('members.index'))->assertSee(route('families.index'), false);
        $this->as('Usher')->get(route('members.index'))->assertDontSee(route('families.index'), false);
    }

    public function test_the_list_shows_name_member_count_and_head(): void
    {
        $this->family('Mensah Family', ['Kofi' => 'Head', 'Ama' => 'Spouse', 'Esi' => 'Child']);
        $this->family('Owusu Family');
        $this->family('Asante Family');

        $page = $this->as('Super Admin')->get(route('families.index'))->assertOk()
            ->assertSee('Mensah Family')->assertSee('Owusu Family')->assertSee('Kofi Mensah');

        $rows = $page->viewData('families')->getCollection()->mapWithKeys(fn ($f) => [$f->family_name => $f->members_count])->all();
        $this->assertSame(['Asante Family' => 0, 'Mensah Family' => 3, 'Owusu Family' => 0], $rows);

        $this->as('Super Admin')->get(route('families.index', ['q' => 'owusu']))->assertSee('Owusu Family')->assertDontSee('Asante Family');
    }

    public function test_a_family_is_created_with_a_tidied_name_and_its_creator(): void
    {
        $user = User::factory()->create()->assignRole('Office Staff');

        $this->actingAs($user)->post(route('families.store'), ['family_name' => "  Boateng   Family \n"])
            ->assertSessionHasNoErrors();

        $family = Family::sole();
        $this->assertSame(['Boateng Family', $user->id], [$family->family_name, (int) $family->created_by]);
    }

    public function test_a_name_is_required_and_not_too_long(): void
    {
        $this->as('Super Admin')->post(route('families.store'), ['family_name' => '   '])->assertSessionHasErrors('family_name');
        $this->as('Super Admin')->post(route('families.store'), ['family_name' => str_repeat('a', 256)])->assertSessionHasErrors('family_name');

        $this->assertSame(0, Family::count());
    }

    public function test_a_look_alike_name_warns_and_is_created_only_when_confirmed(): void
    {
        $existing = $this->family('Mensah Family', ['Kofi' => 'Head']);
        $this->as('Office Staff')->get(route('families.index'))->assertDontSee('Create it anyway');

        foreach (['mensah family', 'MENSAH   FAMILY', ' Mensah Family '] as $name) {
            $this->as('Office Staff')->post(route('families.store'), ['family_name' => $name])
                ->assertSessionHasErrors('family_name')->assertSessionHas('duplicate');
        }
        $this->assertSame(1, Family::count());

        $page = $this->as('Office Staff')->from(route('families.index'))
            ->followingRedirects()->post(route('families.store'), ['family_name' => 'mensah family']);
        $page->assertSee('already exists (1 member)')->assertSee('Create it anyway');

        $this->as('Office Staff')->post(route('families.store'), ['family_name' => 'mensah family', 'confirm_duplicate' => '1'])
            ->assertSessionHasNoErrors();
        $this->assertSame(2, Family::count());
        $this->assertNotSame($existing->id, Family::latest('id')->first()->id);
    }

    public function test_renaming_warns_about_a_look_alike_but_not_about_itself(): void
    {
        $one = $this->family('One Family');
        $two = $this->family('Two Family');

        $this->as('Office Staff')->put(route('families.update', $one), ['family_name' => 'two family'])
            ->assertSessionHasErrors('family_name');
        $this->assertSame('One Family', $one->refresh()->family_name);

        $this->as('Office Staff')->put(route('families.update', $one), ['family_name' => 'two family', 'confirm_duplicate' => '1'])
            ->assertSessionHasNoErrors();
        $this->assertSame('two family', $one->refresh()->family_name);

        // A family is not a look-alike of itself: changing only the capitals of its own name is fine.
        $solo = $this->family('Solo Family');
        $this->as('Office Staff')->put(route('families.update', $solo), ['family_name' => 'SOLO FAMILY'])->assertSessionHasNoErrors();
        $this->assertSame('SOLO FAMILY', $solo->refresh()->family_name);
    }

    public function test_the_family_page_lists_its_members_with_their_roles(): void
    {
        $family = $this->family('Mensah Family', ['Kofi' => 'Head', 'Ama' => 'Spouse']);
        $this->family('Other Family', ['Yaw' => 'Head']);

        $this->as('Pastor')->get(route('families.show', $family))->assertOk()
            ->assertSee('Kofi Mensah')->assertSee('Head')->assertSee('Ama Mensah')->assertSee('Spouse')->assertDontSee('Yaw');
        $this->as('Pastor')->get(route('families.show', 9999))->assertNotFound();
    }

    public function test_a_family_with_members_cannot_be_deleted_but_an_empty_one_can(): void
    {
        $full = $this->family('Full Family', ['Kofi' => 'Head']);
        $empty = $this->family('Empty Family');

        $this->as('Super Admin')->from(route('families.show', $full))->delete(route('families.destroy', $full))
            ->assertRedirect(route('families.show', $full))
            ->assertSessionHas('error');
        $this->assertSame(1, Family::whereKey($full->id)->count());
        $this->assertNotNull(Member::first()->family_id);

        $this->as('Super Admin')->delete(route('families.destroy', $empty))->assertRedirect(route('families.index'));
        $this->assertSame(0, Family::whereKey($empty->id)->count());
    }

    public function test_a_family_with_only_deleted_members_can_be_deleted(): void
    {
        $family = $this->family('Gone Family', ['Kofi' => 'Head']);
        Member::first()->delete();

        $this->as('Super Admin')->delete(route('families.destroy', $family))->assertRedirect(route('families.index'));

        $this->assertSame(0, Family::count());
    }
}
