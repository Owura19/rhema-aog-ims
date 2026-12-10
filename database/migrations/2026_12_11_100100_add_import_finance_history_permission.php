<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * 'import finance history': load the Jan to Jun 2026 workbook figures. Super Admin only.
 * RolesAndPermissionsSeeder has the same line for fresh installs (Super Admin gets every permission).
 * Idempotent, skips a missing role, down() removes this permission only.
 */
return new class extends Migration
{
    private const PERMISSION = 'import finance history';

    public function up(): void
    {
        $this->forgetCache();

        Permission::findOrCreate(self::PERMISSION, 'web');
        Role::where('name', 'Super Admin')->where('guard_name', 'web')->first()?->givePermissionTo(self::PERMISSION);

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
