<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * 'manage payroll' and 'manage non-staff emoluments'. How they reach production (deploys run
 * `migrate`; nobody re-runs seeders). RolesAndPermissionsSeeder has the same names for fresh installs.
 *
 * Idempotent. Only the Super Admin role gets them: salaries are confidential, so no other role is
 * touched. Anyone else (the church's payroll officer) is given them directly, by name, with
 * `php artisan payroll:grant {email}`. down() removes both permissions.
 */
return new class extends Migration
{
    private const PERMISSIONS = ['manage payroll', 'manage non-staff emoluments'];

    public function up(): void
    {
        $this->forgetCache();

        foreach (self::PERMISSIONS as $name) {
            Permission::findOrCreate($name, 'web');
        }

        Role::where('name', 'Super Admin')->where('guard_name', 'web')->first()?->givePermissionTo(self::PERMISSIONS);

        $this->forgetCache();
    }

    public function down(): void
    {
        $this->forgetCache();

        Permission::whereIn('name', self::PERMISSIONS)->where('guard_name', 'web')->get()->each->delete();

        $this->forgetCache();
    }

    private function forgetCache(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
