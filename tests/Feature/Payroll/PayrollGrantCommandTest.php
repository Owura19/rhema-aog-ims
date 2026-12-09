<?php

namespace Tests\Feature\Payroll;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** php artisan payroll:grant {email}: the only way a non-Super-Admin gets the payroll permissions. */
class PayrollGrantCommandTest extends TestCase
{
    use RefreshDatabase;

    private function permissions(): void
    {
        foreach (['manage payroll', 'manage non-staff emoluments'] as $name) {
            Permission::findOrCreate($name, 'web');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_it_gives_both_permissions_directly_to_the_user_and_to_nobody_else(): void
    {
        $this->permissions();
        Role::findOrCreate('Office Staff', 'web');
        $kelvin = User::factory()->create(['email' => 'kelvin@example.test'])->assignRole('Office Staff');
        $other = User::factory()->create(['email' => 'other@example.test'])->assignRole('Office Staff');

        $this->artisan('payroll:grant', ['email' => 'Kelvin@Example.test'])->assertExitCode(0);

        $kelvin = $kelvin->fresh();
        $this->assertTrue($kelvin->can('manage payroll'));
        $this->assertTrue($kelvin->can('manage non-staff emoluments'));
        $this->assertFalse($other->fresh()->can('manage payroll'));
        $this->assertFalse($other->fresh()->can('manage non-staff emoluments'));
        $this->assertFalse(Role::findByName('Office Staff', 'web')->hasPermissionTo('manage payroll'));
    }

    public function test_running_it_twice_is_harmless(): void
    {
        $this->permissions();
        $user = User::factory()->create(['email' => 'kelvin@example.test']);

        $this->artisan('payroll:grant', ['email' => 'kelvin@example.test'])->assertExitCode(0);
        $this->artisan('payroll:grant', ['email' => 'kelvin@example.test'])->assertExitCode(0);

        $this->assertCount(2, $user->fresh()->getDirectPermissions());
    }

    public function test_it_fails_loudly_when_the_user_is_not_found_and_changes_nothing(): void
    {
        $this->permissions();
        $user = User::factory()->create(['email' => 'someone@example.test']);

        $this->artisan('payroll:grant', ['email' => 'nobody@example.test'])
            ->expectsOutputToContain('No user with the email')
            ->assertExitCode(1);

        $this->assertCount(0, $user->fresh()->getDirectPermissions());
    }

    public function test_it_fails_when_the_permissions_do_not_exist_yet(): void
    {
        // The migration creates them in the test database, so take them away again first.
        Permission::whereIn('name', ['manage payroll', 'manage non-staff emoluments'])->get()->each->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $user = User::factory()->create(['email' => 'kelvin@example.test']);

        $this->artisan('payroll:grant', ['email' => 'kelvin@example.test'])
            ->expectsOutputToContain('migrate')
            ->assertExitCode(1);

        $this->assertCount(0, $user->fresh()->getDirectPermissions());
    }

    public function test_revoke_takes_them_away_again(): void
    {
        $this->permissions();
        $user = User::factory()->create(['email' => 'kelvin@example.test']);
        $this->artisan('payroll:grant', ['email' => 'kelvin@example.test'])->assertExitCode(0);

        $this->artisan('payroll:grant', ['email' => 'kelvin@example.test', '--revoke' => true])->assertExitCode(0);

        $this->assertFalse($user->fresh()->can('manage payroll'));
    }
}
