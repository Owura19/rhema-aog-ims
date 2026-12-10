<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Two new permissions, so Office Staff can run the fingerprint devices and set up services
 * without becoming a Super Admin. RolesAndPermissionsSeeder has the same lines for fresh installs.
 *
 *  - 'manage biometric devices': Super Admin, Office Staff. Opens the device pages, adds and edits
 *    devices, tests the connection and re-runs waiting punches. The connection key, and deleting a
 *    device, stay Super Admin only (role-gated routes).
 *  - 'create church services': Super Admin, Pastor, HOD (who could already do this by role) and
 *    Office Staff. Create and edit only. Deleting a service also deletes its attendance, so that
 *    stays Super Admin / Pastor / HOD only.
 *
 * Idempotent. Grants only to roles that exist. There is no Gate::before, so Super Admin is
 * granted explicitly. down() removes these two permissions and nothing else.
 */
return new class extends Migration
{
    private const GRANTS = [
        'manage biometric devices' => ['Super Admin', 'Office Staff'],
        'create church services'   => ['Super Admin', 'Pastor', 'HOD', 'Office Staff'],
    ];

    public function up(): void
    {
        $this->forgetCache();

        foreach (self::GRANTS as $permission => $roles) {
            Permission::findOrCreate($permission, 'web');

            foreach ($roles as $roleName) {
                Role::where('name', $roleName)->where('guard_name', 'web')->first()?->givePermissionTo($permission);
            }
        }

        $this->forgetCache();
    }

    public function down(): void
    {
        $this->forgetCache();

        Permission::whereIn('name', array_keys(self::GRANTS))->where('guard_name', 'web')->get()->each->delete();

        $this->forgetCache();
    }

    private function forgetCache(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
