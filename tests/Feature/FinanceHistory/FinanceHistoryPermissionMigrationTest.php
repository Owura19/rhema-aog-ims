<?php

namespace Tests\Feature\FinanceHistory;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Migration 2026_12_11_100100_add_import_finance_history_permission: Super Admin only, safe to re-run. */
class FinanceHistoryPermissionMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_11_100100_add_import_finance_history_permission.php');
    }

    public function test_only_super_admin_gets_it_and_a_second_run_changes_nothing(): void
    {
        foreach (['Super Admin', 'Finance Officer', 'Pastor', 'Office Staff'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $this->migration()->up();
        $this->migration()->up();

        $this->assertSame(1, Permission::where('name', 'import finance history')->count());
        $this->assertSame(['Super Admin'], Role::whereHas('permissions', fn ($q) => $q->where('name', 'import finance history'))->pluck('name')->all());
    }

    public function test_it_does_not_fail_without_the_role_and_down_removes_only_this_permission(): void
    {
        $this->migration()->up();
        $this->assertSame(1, Permission::where('name', 'import finance history')->count());

        Permission::findOrCreate('view finance', 'web');
        $this->migration()->down();
        $this->migration()->down();

        $this->assertSame(0, Permission::where('name', 'import finance history')->count());
        $this->assertSame(1, Permission::where('name', 'view finance')->count());
    }
}
