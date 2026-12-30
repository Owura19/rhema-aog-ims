<?php

namespace Tests\Feature\Funeral;

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Migration 2026_12_30_100000 ('record funeral payments') and config/funeral.php. */
class FuneralCollectionsPermissionAndConfigTest extends TestCase
{
    use RefreshDatabase;

    private const NAME = 'record funeral payments';

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_30_100000_add_record_funeral_payments_permission.php');
    }

    private function productionLikeRoles(): void
    {
        Permission::findOrCreate('view members', 'web');
        foreach (['Super Admin', 'Pastor', 'Finance Officer', 'Funeral Officer', 'Office Staff'] as $role) {
            Role::findOrCreate($role, 'web')->givePermissionTo('view members');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_migrating_creates_the_permission(): void
    {
        $this->assertSame(1, Permission::where('name', self::NAME)->count());
    }

    public function test_it_goes_to_super_admin_funeral_officer_and_finance_officer_only(): void
    {
        $this->productionLikeRoles();

        $this->migration()->up();

        foreach (['Super Admin', 'Funeral Officer', 'Finance Officer'] as $name) {
            $this->assertTrue(Role::findByName($name, 'web')->hasPermissionTo(self::NAME), $name);
        }
        foreach (['Pastor', 'Office Staff'] as $name) {
            $this->assertFalse(Role::findByName($name, 'web')->hasPermissionTo(self::NAME), $name);
        }
    }

    public function test_void_and_manage_stay_with_manage_funeral_so_finance_officer_gets_neither_view_nor_manage(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $finance = Role::findByName('Finance Officer', 'web');
        $this->assertTrue($finance->hasPermissionTo(self::NAME));
        $this->assertFalse($finance->hasPermissionTo('manage funeral'));
        $this->assertFalse($finance->hasPermissionTo('view funeral'));
        $this->assertTrue(Role::findByName('Funeral Officer', 'web')->hasPermissionTo('manage funeral'));
    }

    public function test_running_it_twice_is_harmless_and_missing_roles_are_skipped(): void
    {
        $this->migration()->up();
        $this->migration()->up();

        $this->assertSame(1, Permission::where('name', self::NAME)->count());
        $this->assertSame(0, Role::whereIn('name', ['Finance Officer', 'Super Admin'])->count());
    }

    public function test_down_removes_the_permission(): void
    {
        $this->productionLikeRoles();
        $this->migration()->up();

        $this->migration()->down();

        $this->assertSame(0, Permission::where('name', self::NAME)->count());
        $this->assertFalse(Role::findByName('Super Admin', 'web')->fresh()->permissions->contains('name', self::NAME));
    }

    public function test_the_seeder_and_the_migration_agree(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->assertSame(
            ['Finance Officer', 'Funeral Officer', 'Super Admin'],
            Role::whereHas('permissions', fn ($q) => $q->where('name', self::NAME))->orderBy('name')->pluck('name')->all(),
        );
    }

    public function test_sms_receipts_are_off_and_the_cutover_date_is_the_first_of_january_2027_by_default(): void
    {
        $this->assertFalse(config('funeral.sms_receipts'));
        $this->assertSame('2027-01-01', config('funeral.cutover_date'));
    }

    public function test_the_config_file_reads_the_env_switch(): void
    {
        $load = function (?string $value): array {
            $value === null ? putenv('FUNERAL_SMS_RECEIPTS') : putenv('FUNERAL_SMS_RECEIPTS='.$value);
            unset($_ENV['FUNERAL_SMS_RECEIPTS'], $_SERVER['FUNERAL_SMS_RECEIPTS']);

            return require config_path('funeral.php');
        };

        try {
            $this->assertFalse($load(null)['sms_receipts'], 'unset');
            $this->assertFalse($load('false')['sms_receipts']);
            $this->assertFalse($load('')['sms_receipts'], 'empty');
            $this->assertTrue($load('true')['sms_receipts']);
        } finally {
            putenv('FUNERAL_SMS_RECEIPTS');
        }
    }
}
