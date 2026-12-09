<?php

namespace Tests\Feature\Payroll;

use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** The user-management screen can never hand out the payroll permissions to a non-Super-Admin. */
class PayrollNotGrantableFromUsersScreenTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = User::factory()->create()->assignRole('Super Admin');
    }

    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'New Person', 'email' => 'new@example.test', 'role' => 'Office Staff',
            'password' => 'Secret-pass-1', 'password_confirmation' => 'Secret-pass-1',
        ];
    }

    public function test_after_seeding_only_super_admin_holds_the_payroll_permissions(): void
    {
        foreach (['manage payroll', 'manage non-staff emoluments'] as $permission) {
            $this->assertSame(['Super Admin'], Role::whereHas('permissions', fn ($q) => $q->where('name', $permission))->pluck('name')->all());
        }
    }

    public function test_creating_a_user_ignores_permissions_sent_with_the_form(): void
    {
        $this->actingAs($this->admin)->post(route('users.store'), $this->payload([
            'permissions' => ['manage payroll', 'manage non-staff emoluments'],
        ]))->assertRedirect(route('users.index'));

        $user = User::where('email', 'new@example.test')->first();
        $this->assertFalse($user->can('manage payroll'));
        $this->assertFalse($user->can('manage non-staff emoluments'));
        $this->assertCount(0, $user->getDirectPermissions());
    }

    public function test_updating_a_user_cannot_add_payroll_permissions(): void
    {
        $user = User::factory()->create()->assignRole('Office Staff');

        $this->actingAs($this->admin)->put(route('users.update', $user), [
            'name' => $user->name, 'email' => $user->email, 'role' => 'Office Staff',
            'permissions' => ['manage payroll'],
        ])->assertRedirect(route('users.index'));

        $this->assertFalse($user->fresh()->can('manage payroll'));
    }

    public function test_a_role_that_somehow_holds_a_payroll_permission_cannot_be_assigned_here(): void
    {
        Role::findByName('Pastor', 'web')->givePermissionTo('manage payroll');

        $this->actingAs($this->admin)->post(route('users.store'), $this->payload(['role' => 'Pastor']))
            ->assertSessionHasErrors('role');

        $this->assertNull(User::where('email', 'new@example.test')->first());
    }

    public function test_editing_a_user_with_a_direct_grant_keeps_the_grant(): void
    {
        $kelvin = User::factory()->create()->assignRole('Office Staff');
        $kelvin->givePermissionTo(['manage payroll', 'manage non-staff emoluments']);

        $this->actingAs($this->admin)->put(route('users.update', $kelvin), [
            'name' => 'Kelvin Renamed', 'email' => $kelvin->email, 'role' => 'Office Staff',
        ])->assertRedirect(route('users.index'));

        $this->assertTrue($kelvin->fresh()->can('manage payroll'));
    }

    public function test_super_admin_can_still_be_assigned(): void
    {
        $this->actingAs($this->admin)->post(route('users.store'), $this->payload(['role' => 'Super Admin']))
            ->assertRedirect(route('users.index'));

        $this->assertTrue(User::where('email', 'new@example.test')->first()->can('manage payroll'));
    }
}
