<?php

namespace Tests\Feature\Funeral;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Migration 2026_12_22_100000_add_funeral_permissions: up, down, re-run, missing roles. */
class FuneralPermissionsMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_22_100000_add_funeral_permissions.php');
    }

    private function productionLikeRoles(): void
    {
        Permission::findOrCreate('view members', 'web');
        foreach (['Super Admin', 'Pastor', 'Office Staff', 'Usher'] as $role) {
            Role::findOrCreate($role, 'web')->givePermissionTo('view members');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_migrating_creates_both_permissions_and_the_role(): void
    {
        $this->assertSame(2, Permission::whereIn('name', ['view funeral', 'manage funeral'])->count());
        $this->assertSame(1, Role::where('name', 'Funeral Officer')->count());
    }

    public function test_grants_super_admin_both_pastor_view_only_and_officer_both(): void
    {
        $this->productionLikeRoles();

        $this->migration()->up();

        $admin = Role::findByName('Super Admin', 'web');
        $pastor = Role::findByName('Pastor', 'web');
        $officer = Role::findByName('Funeral Officer', 'web');
        $this->assertTrue($admin->hasPermissionTo('view funeral') && $admin->hasPermissionTo('manage funeral'));
        $this->assertTrue($pastor->hasPermissionTo('view funeral'));
        $this->assertFalse($pastor->hasPermissionTo('manage funeral'));
        $this->assertTrue($officer->hasPermissionTo('view funeral') && $officer->hasPermissionTo('manage funeral'));
        foreach (['Office Staff', 'Usher'] as $name) {
            $this->assertFalse(Role::findByName($name, 'web')->hasPermissionTo('view funeral'), $name);
        }
    }

    public function test_it_copes_with_roles_that_do_not_exist(): void
    {
        $this->migration()->up();

        $this->assertSame(0, Role::whereIn('name', ['Pastor', 'Super Admin'])->count());
        $this->assertSame(2, Permission::whereIn('name', ['view funeral', 'manage funeral'])->count());
    }

    public function test_running_it_again_changes_nothing(): void
    {
        $this->productionLikeRoles();
        $this->migration()->up();
        $permissions = Permission::count();
        $roles = Role::count();
        $grants = Role::withCount('permissions')->get()->sum('permissions_count');

        $this->migration()->up();

        $this->assertSame($permissions, Permission::count());
        $this->assertSame($roles, Role::count());
        $this->assertSame($grants, Role::withCount('permissions')->get()->sum('permissions_count'));
    }

    public function test_down_removes_only_the_funeral_permissions_and_role(): void
    {
        $this->productionLikeRoles();
        $this->migration()->up();
        $others = Permission::whereNotIn('name', ['view funeral', 'manage funeral'])->orderBy('name')->pluck('name')->all();

        $this->migration()->down();

        $this->assertSame(0, Permission::whereIn('name', ['view funeral', 'manage funeral'])->count());
        $this->assertSame(0, Role::where('name', 'Funeral Officer')->count());
        $this->assertSame($others, Permission::orderBy('name')->pluck('name')->all());
        $this->assertTrue(Role::findByName('Pastor', 'web')->hasPermissionTo('view members'));
    }
}
