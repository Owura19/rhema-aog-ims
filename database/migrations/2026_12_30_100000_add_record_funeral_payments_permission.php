<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * 'record funeral payments': take funeral dues and levies and print their receipts (built in later
 * stages). Voiding stays under 'manage funeral'. How it reaches production (deploys run `migrate`;
 * nobody re-runs seeders). RolesAndPermissionsSeeder has the same lines for fresh installs.
 *
 * Idempotent. Super Admin, Funeral Officer and Finance Officer get it (no Gate::before). A role that
 * does not exist is skipped. down() removes the permission.
 */
return new class extends Migration
{
    private const PERMISSION = 'record funeral payments';

    private const ROLES = ['Super Admin', 'Funeral Officer', 'Finance Officer'];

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
