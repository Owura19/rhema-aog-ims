<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * 'view weekly report' — how it reaches production (deploys run `migrate`; nobody re-runs
 * seeders). RolesAndPermissionsSeeder has the same lines for fresh installs.
 *
 * Idempotent. Grants only to roles that already exist, and grants Super Admin explicitly:
 * there is no Gate::before. Office Staff does not get it. down() removes this permission.
 */
return new class extends Migration
{
    private const PERMISSION = 'view weekly report';

    private const ROLES = ['Super Admin', 'Finance Officer', 'Pastor'];

    public function up(): void
    {
        $this->forgetCache();

        Permission::findOrCreate(self::PERMISSION, 'web');

        foreach (self::ROLES as $roleName) {
            Role::where('name', $roleName)->where('guard_name', 'web')->first()?->givePermissionTo(self::PERMISSION);
        }

        $this->forgetCache();
    }

    public function down(): void
    {
        $this->forgetCache();

        Permission::where('name', self::PERMISSION)->where('guard_name', 'web')->get()->each->delete();

        $this->forgetCache();
    }

    private function forgetCache(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
