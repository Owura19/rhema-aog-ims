<?php

namespace Tests\Feature\Payroll;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Migration 2026_12_10_100000_add_payroll_permissions: up, down, re-run; Super Admin only. */
class PayrollPermissionMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const NAMES = ['manage payroll', 'manage non-staff emoluments'];

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_10_100000_add_payroll_permissions.php');
    }

    private function roles(): void
    {
        foreach (['Super Admin', 'Pastor', 'Finance Officer', 'Office Staff', 'Member'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_it_gives_both_permissions_to_super_admin_and_to_no_other_role(): void
    {
        $this->roles();

        $this->migration()->up();
        $this->migration()->up();

        foreach (self::NAMES as $name) {
            $this->assertSame(1, Permission::where('name', $name)->count());
            $this->assertSame(['Super Admin'], Role::whereHas('permissions', fn ($q) => $q->where('name', $name))->pluck('name')->all());
        }
    }

    public function test_it_does_not_fail_when_super_admin_does_not_exist(): void
    {
        $this->migration()->up();

        foreach (self::NAMES as $name) {
            $this->assertSame(1, Permission::where('name', $name)->count());
        }
        $this->assertFalse(Role::where("name", "Super Admin")->exists());
    }

    public function test_down_removes_both_permissions_and_nothing_else(): void
    {
        $this->roles();
        Permission::findOrCreate('view finance', 'web');
        Role::findByName('Finance Officer', 'web')->givePermissionTo('view finance');
        $this->migration()->up();

        $this->migration()->down();
        $this->migration()->down();

        $this->assertSame(0, Permission::whereIn('name', self::NAMES)->count());
        $this->assertTrue(Role::findByName('Finance Officer', 'web')->hasPermissionTo('view finance'));
    }
}
