<?php

namespace Tests\Feature\Families;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Migration 2026_12_21_100000_add_view_families_permission: up, down and re-run. */
class ViewFamiliesPermissionMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_21_100000_add_view_families_permission.php');
    }

    private function productionLikeRoles(): void
    {
        Permission::findOrCreate('view members', 'web');
        Permission::findOrCreate('edit members', 'web');
        Role::findOrCreate('Super Admin', 'web')->givePermissionTo('view members');
        Role::findOrCreate('Pastor', 'web')->givePermissionTo('view members');
        Role::findOrCreate('Data Entry', 'web')->givePermissionTo(['view members', 'edit members']);
        Role::findOrCreate('Office Staff', 'web')->givePermissionTo(['view members', 'edit members']);
        Role::findOrCreate('Usher', 'web')->givePermissionTo('view members');
        Role::findOrCreate('Member', 'web');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_migrating_creates_the_permission(): void
    {
        $this->assertSame(1, Permission::where('name', 'view families')->count());
    }

    public function test_it_grants_super_admin_pastor_and_every_role_that_can_edit_members(): void
    {
        $this->productionLikeRoles();

        $this->migration()->up();

        foreach (['Super Admin', 'Pastor', 'Data Entry', 'Office Staff'] as $role) {
            $this->assertTrue(Role::findByName($role, 'web')->hasPermissionTo('view families'), $role);
        }
        foreach (['Usher', 'Member'] as $role) {
            $this->assertFalse(Role::findByName($role, 'web')->hasPermissionTo('view families'), $role);
        }
        $this->assertTrue(Role::findByName('Usher', 'web')->hasPermissionTo('view members'));
    }

    public function test_it_copes_with_roles_that_do_not_exist(): void
    {
        $roles = Role::count();

        $this->migration()->up();

        $this->assertSame($roles, Role::count());
        $this->assertSame(0, Role::whereIn('name', ['Pastor', 'Super Admin', 'Office Staff'])->count());
        $this->assertSame(1, Permission::where('name', 'view families')->count());
    }

    public function test_running_it_again_changes_nothing(): void
    {
        $this->productionLikeRoles();
        $this->migration()->up();
        $permissions = Permission::count();
        $grants = Role::withCount('permissions')->get()->sum('permissions_count');

        $this->migration()->up();

        $this->assertSame($permissions, Permission::count());
        $this->assertSame($grants, Role::withCount('permissions')->get()->sum('permissions_count'));
    }

    public function test_down_removes_only_this_permission(): void
    {
        $this->productionLikeRoles();
        $this->migration()->up();
        $others = Permission::where('name', '!=', 'view families')->orderBy('name')->pluck('name')->all();

        $this->migration()->down();

        $this->assertSame(0, Permission::where('name', 'view families')->count());
        $this->assertSame($others, Permission::orderBy('name')->pluck('name')->all());
        $this->assertTrue(Role::findByName('Pastor', 'web')->hasPermissionTo('view members'));
    }
}
