<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Office Staff may open the weekly report and download its PDF ('view weekly report', created by
 * migration 2026_11_30_100100). RolesAndPermissionsSeeder has the same line for fresh installs.
 *
 * Idempotent: safe to run twice. Creates the permission if it is somehow missing and grants it
 * only if the Office Staff role exists. down() takes it back from Office Staff only; the
 * permission itself and every other role's grant stay.
 */
return new class extends Migration
{
    private const PERMISSION = 'view weekly report';

    private const ROLE = 'Office Staff';

    public function up(): void
    {
        $this->forgetCache();

        Permission::findOrCreate(self::PERMISSION, 'web');
        $this->role()?->givePermissionTo(self::PERMISSION);

        $this->forgetCache();
    }

    public function down(): void
    {
        $this->forgetCache();

        if (Permission::where('name', self::PERMISSION)->where('guard_name', 'web')->exists()) {
            $this->role()?->revokePermissionTo(self::PERMISSION);
        }

        $this->forgetCache();
    }

    private function role(): ?Role
    {
        return Role::where('name', self::ROLE)->where('guard_name', 'web')->first();
    }

    private function forgetCache(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
