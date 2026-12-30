<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Funeral board records: 'view funeral' (profile card, Funeral page) and 'manage funeral'
 * (link and unlink a funeral membership). How they reach production (deploys run `migrate`;
 * nobody re-runs seeders). RolesAndPermissionsSeeder has the same lines for fresh installs.
 *
 * Idempotent. Super Admin gets both (no Gate::before), Pastor gets view only, and the new
 * Funeral Officer role gets both. A role that does not exist is skipped.
 * down() removes the 2 permissions and the Funeral Officer role.
 */
return new class extends Migration
{
    private const PERMISSIONS = ['view funeral', 'manage funeral'];

    private const OFFICER = 'Funeral Officer';

    public function up(): void
    {
        $this->forgetCache();

        foreach (self::PERMISSIONS as $name) {
            Permission::findOrCreate($name, 'web');
        }

        Role::findOrCreate(self::OFFICER, 'web');

        $grants = [
            'Super Admin' => self::PERMISSIONS,
            'Pastor' => ['view funeral'],
            self::OFFICER => self::PERMISSIONS,
        ];

        foreach ($grants as $roleName => $permissions) {
            Role::where('name', $roleName)->where('guard_name', 'web')->first()?->givePermissionTo($permissions);
        }

        $this->forgetCache();
    }

    public function down(): void
    {
        $this->forgetCache();

        Role::where('name', self::OFFICER)->where('guard_name', 'web')->get()->each->delete();
        Permission::whereIn('name', self::PERMISSIONS)->where('guard_name', 'web')->get()->each->delete();

        $this->forgetCache();
    }

    private function forgetCache(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
