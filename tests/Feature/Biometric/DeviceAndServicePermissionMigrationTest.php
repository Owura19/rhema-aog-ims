<?php

namespace Tests\Feature\Biometric;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Migration 2026_12_10_110000_add_device_and_service_permissions_for_office_staff: up, down and re-run. */
class DeviceAndServicePermissionMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const ROLES = ['Super Admin', 'Pastor', 'HOD', 'Cell Leader', 'Office Staff', 'Finance Officer', 'Usher', 'Member'];

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_10_110000_add_device_and_service_permissions_for_office_staff.php');
    }

    private function holders(string $permission): array
    {
        return Role::whereHas('permissions', fn ($q) => $q->where('name', $permission))->orderBy('name')->pluck('name')->all();
    }

    private function production(): void
    {
        foreach (self::ROLES as $role) {
            Role::findOrCreate($role, 'web');
        }
    }

    public function test_it_grants_exactly_the_agreed_roles_and_is_safe_to_run_twice(): void
    {
        $this->production();

        $this->migration()->up();
        $this->migration()->up();

        $this->assertSame(['Office Staff', 'Super Admin'], $this->holders('manage biometric devices'));
        $this->assertSame(['HOD', 'Office Staff', 'Pastor', 'Super Admin'], $this->holders('create church services'));
        $this->assertSame(1, Permission::where('name', 'manage biometric devices')->count());
        $this->assertSame(1, Permission::where('name', 'create church services')->count());
    }

    public function test_it_does_not_fail_when_the_roles_do_not_exist(): void
    {
        $this->migration()->up();

        $this->assertSame([], $this->holders('manage biometric devices'));
        $this->assertSame([], $this->holders('create church services'));
        $this->assertSame(1, Permission::where('name', 'create church services')->count());
    }

    public function test_down_removes_only_these_two_permissions(): void
    {
        $this->production();
        Permission::findOrCreate('view attendance', 'web');
        Role::findByName('Office Staff', 'web')->givePermissionTo('view attendance');
        $this->migration()->up();

        $this->migration()->down();
        $this->migration()->down();

        $this->assertSame(0, Permission::whereIn('name', ['manage biometric devices', 'create church services'])->count());
        $this->assertTrue(Role::findByName('Office Staff', 'web')->hasPermissionTo('view attendance'));
    }
}
