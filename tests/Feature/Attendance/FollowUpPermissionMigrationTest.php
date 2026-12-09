<?php

namespace Tests\Feature\Attendance;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Migration 2026_12_09_100000_add_attendance_follow_up_permission: up, down and re-run. */
class FollowUpPermissionMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const ROLES = ['Super Admin', 'Pastor', 'HOD', 'Cell Leader', 'Data Entry', 'Usher', 'Office Staff', 'Member'];

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_09_100000_add_attendance_follow_up_permission.php');
    }

    private function production(): void
    {
        Permission::findOrCreate('view attendance', 'web');
        foreach (self::ROLES as $role) {
            Role::findOrCreate($role, 'web')->givePermissionTo('view attendance');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function holders(): array
    {
        return Role::whereHas('permissions', fn ($q) => $q->where('name', 'view attendance follow-up'))->orderBy('name')->pluck('name')->all();
    }

    public function test_it_gives_pastor_hod_cell_leader_and_super_admin_the_permission_and_nobody_else(): void
    {
        $this->production();

        $this->migration()->up();
        $this->migration()->up();

        $this->assertSame(['Cell Leader', 'HOD', 'Pastor', 'Super Admin'], $this->holders());
        $this->assertSame(1, Permission::where('name', 'view attendance follow-up')->count());
        foreach (['Data Entry', 'Usher', 'Office Staff', 'Member'] as $role) {
            $this->assertFalse(Role::findByName($role, 'web')->hasPermissionTo('view attendance follow-up'), $role);
        }
    }

    public function test_it_does_not_fail_when_the_roles_do_not_exist(): void
    {
        $this->migration()->up();

        $this->assertSame([], $this->holders());
        $this->assertSame(1, Permission::where('name', 'view attendance follow-up')->count());
    }

    public function test_down_removes_the_permission_and_leaves_view_attendance_alone(): void
    {
        $this->production();
        $this->migration()->up();

        $this->migration()->down();
        $this->migration()->down();

        $this->assertSame(0, Permission::where('name', 'view attendance follow-up')->count());
        $this->assertTrue(Role::findByName('Usher', 'web')->hasPermissionTo('view attendance'));
        $this->assertTrue(Role::findByName('Pastor', 'web')->hasPermissionTo('view attendance'));
    }
}
