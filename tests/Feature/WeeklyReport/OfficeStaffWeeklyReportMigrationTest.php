<?php

namespace Tests\Feature\WeeklyReport;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Migration 2026_12_06_100000_grant_weekly_report_to_office_staff: up, down and re-run. */
class OfficeStaffWeeklyReportMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function first(): Migration
    {
        return require database_path('migrations/2026_11_30_100100_add_weekly_report_permission.php');
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_06_100000_grant_weekly_report_to_office_staff.php');
    }

    /** Production as it is before this change: the first migration has run. */
    private function production(): void
    {
        Permission::findOrCreate('view finance', 'web');
        Permission::findOrCreate('create finance', 'web');
        foreach (['Super Admin', 'Pastor', 'Office Staff', 'Finance Officer', 'Usher', 'HOD', 'Pledge Officer', 'Member'] as $role) {
            Role::findOrCreate($role, 'web')->givePermissionTo('view finance');
        }
        Role::findByName('Office Staff', 'web')->givePermissionTo('create finance');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->first()->up();
    }

    private function holders(): array
    {
        return Role::whereHas('permissions', fn ($q) => $q->where('name', 'view weekly report'))->orderBy('name')->pluck('name')->all();
    }

    private function officeStaffPermissions(): array
    {
        return Role::findByName('Office Staff', 'web')->permissions()->orderBy('name')->pluck('name')->all();
    }

    public function test_it_adds_office_staff_and_nothing_else_and_is_safe_to_run_twice(): void
    {
        $this->production();
        $this->assertSame(['Finance Officer', 'Pastor', 'Super Admin'], $this->holders());

        $this->migration()->up();
        $this->migration()->up();

        $this->assertSame(['Finance Officer', 'Office Staff', 'Pastor', 'Super Admin'], $this->holders());
        $this->assertSame(['create finance', 'view finance', 'view weekly report'], $this->officeStaffPermissions());
        $this->assertSame(1, Permission::where('name', 'view weekly report')->count());
        $this->assertTrue(Role::findByName('Office Staff', 'web')->hasPermissionTo('view weekly report'));
    }

    public function test_it_gives_no_other_role_the_permission(): void
    {
        $this->production();
        $this->migration()->up();

        foreach (['Usher', 'HOD', 'Pledge Officer', 'Member'] as $role) {
            $this->assertFalse(Role::findByName($role, 'web')->hasPermissionTo('view weekly report'), $role);
        }
    }

    public function test_it_does_not_fail_when_the_role_does_not_exist(): void
    {
        $this->migration()->up();

        $this->assertSame([], $this->holders());
        $this->assertSame(1, Permission::where('name', 'view weekly report')->count());
    }

    public function test_down_takes_it_from_office_staff_only(): void
    {
        $this->production();
        $this->migration()->up();

        $this->migration()->down();
        $this->migration()->down();

        $this->assertSame(['Finance Officer', 'Pastor', 'Super Admin'], $this->holders());
        $this->assertSame(['create finance', 'view finance'], $this->officeStaffPermissions());
        $this->assertSame(1, Permission::where('name', 'view weekly report')->count());
    }
}
