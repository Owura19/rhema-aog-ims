<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * 'view attendance follow-up' — the absentee list (names with phone numbers) and its Excel
 * export. How it reaches production (deploys run `migrate`; nobody re-runs seeders).
 * RolesAndPermissionsSeeder has the same lines for fresh installs.
 *
 * Idempotent. Grants only to roles that already exist, and grants Super Admin explicitly:
 * there is no Gate::before. Pastor, HOD and Cell Leader get it; Usher, Data Entry and Office
 * Staff do not. down() removes this permission.
 */
return new class extends Migration
{
    private const PERMISSION = 'view attendance follow-up';

    private const ROLES = ['Super Admin', 'Pastor', 'HOD', 'Cell Leader'];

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
