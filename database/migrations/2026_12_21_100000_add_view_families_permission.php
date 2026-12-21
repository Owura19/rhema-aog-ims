<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * 'view families': the Families list and each household page. Creating and renaming a family
 * need 'edit members' and deleting one 'delete members', as for members.
 * How it reaches production (deploys run `migrate`; nobody re-runs seeders).
 * RolesAndPermissionsSeeder has the same lines for fresh installs.
 *
 * Idempotent. Super Admin, Pastor and every role that has 'edit members' today are granted it;
 * a role that does not exist is skipped. down() removes this permission only.
 */
return new class extends Migration
{
    private const PERMISSION = 'view families';

    public function up(): void
    {
        $this->forgetCache();

        Permission::findOrCreate(self::PERMISSION, 'web');

        $roles = Role::where('guard_name', 'web')
            ->where(fn ($query) => $query->whereIn('name', ['Super Admin', 'Pastor'])
                ->orWhereHas('permissions', fn ($permissions) => $permissions->where('name', 'edit members')))
            ->get();

        foreach ($roles as $role) {
            $role->givePermissionTo(self::PERMISSION);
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
