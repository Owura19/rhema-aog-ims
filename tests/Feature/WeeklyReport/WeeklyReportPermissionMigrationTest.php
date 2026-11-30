<?php

namespace Tests\Feature\WeeklyReport;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Migration 2026_11_30_100100_add_weekly_report_permission: up, down and re-run. */
class WeeklyReportPermissionMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): Migration
    {
        return require database_path('migrations/2026_11_30_100100_add_weekly_report_permission.php');
    }

    private function productionLikeRoles(): void
    {
        Permission::findOrCreate('view finance', 'web');
        foreach (['Super Admin', 'Pastor', 'Office Staff', 'Finance Officer', 'Usher', 'HOD', 'Pledge Officer', 'Member'] as $role) {
            Role::findOrCreate($role, 'web')->givePermissionTo('view finance');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function holders(): array
    {
        return Role::whereHas('permissions', fn ($q) => $q->where('name', 'view weekly report'))->orderBy('name')->pluck('name')->all();
    }

    public function test_it_grants_exactly_super_admin_finance_officer_and_pastor(): void
    {
        $this->productionLikeRoles();

        $this->migration()->up();
        $this->migration()->up();

        $this->assertSame(['Finance Officer', 'Pastor', 'Super Admin'], $this->holders());
        $this->assertSame(1, Permission::where('name', 'view weekly report')->count());
        $this->assertTrue(Role::findByName('Office Staff', 'web')->hasPermissionTo('view finance'));
    }

    public function test_down_removes_only_this_permission(): void
    {
        $this->productionLikeRoles();
        $this->migration()->up();
        $others = Permission::where('name', '!=', 'view weekly report')->orderBy('name')->pluck('name')->all();

        $this->migration()->down();

        $this->assertSame($others, Permission::orderBy('name')->pluck('name')->all());
    }
}
