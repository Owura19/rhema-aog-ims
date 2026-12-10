<?php

namespace Tests\Feature\Biometric;

use App\Models\AttendanceLog;
use App\Models\BiometricDevice;
use App\Models\ChurchService;
use App\Models\Member;
use App\Models\User;

/**
 * Office Staff run the fingerprint devices and set up services ('manage biometric devices' and
 * 'create church services'), but the connection key, deleting a device and deleting a service
 * stay with the roles that had them.
 */
class OfficeStaffDevicesAndServicesTest extends BiometricTestCase
{
    private function as(string $role): User
    {
        return User::factory()->create()->assignRole($role);
    }

    private function serviceForm(array $over = []): array
    {
        return $over + [
            'name' => 'Joint Service', 'service_type' => 'Special Event', 'service_date' => '2026-11-29',
            'start_time' => '08:00', 'status' => 'Scheduled',
        ];
    }

    // ── devices ───────────────────────────────────────────────────────

    public function test_office_staff_can_open_the_device_list_and_a_device(): void
    {
        $device = $this->device(['name' => 'Gate Reader']);
        $office = $this->as('Office Staff');

        $this->actingAs($office)->get(route('devices.index'))->assertOk()->assertSee('Gate Reader');
        $this->actingAs($office)->get(route('devices.show', $device))->assertOk();
    }

    public function test_office_staff_can_add_and_edit_a_device(): void
    {
        $office = $this->as('Office Staff');

        $this->actingAs($office)->post(route('devices.store'), ['name' => 'Side Door', 'is_active' => 1])->assertRedirect(route('devices.index'));
        $device = BiometricDevice::where('name', 'Side Door')->firstOrFail();

        $this->actingAs($office)->get(route('devices.edit', $device))->assertOk();
        $this->actingAs($office)->put(route('devices.update', $device), ['name' => 'Side Door 2', 'is_active' => 1])->assertRedirect(route('devices.index'));
        $this->assertSame('Side Door 2', $device->fresh()->name);
    }

    public function test_office_staff_cannot_make_or_revoke_a_key_or_delete_a_device(): void
    {
        [$device, $key] = $this->keyedDevice();
        $hash = $device->api_token_hash;
        $office = $this->as('Office Staff');

        $this->actingAs($office)->post(route('devices.key.generate', $device))->assertForbidden();
        $this->actingAs($office)->delete(route('devices.key.revoke', $device))->assertForbidden();
        $this->actingAs($office)->delete(route('devices.destroy', $device))->assertForbidden();

        $this->assertSame($hash, $device->fresh()->api_token_hash);
        $this->assertNotNull(BiometricDevice::find($device->id));
    }

    public function test_the_device_page_hides_the_key_and_delete_buttons_from_office_staff_but_not_super_admin(): void
    {
        $device = $this->device();

        $this->actingAs($this->as('Office Staff'))->get(route('devices.show', $device))->assertOk()
            ->assertDontSee(route('devices.key.generate', $device))->assertSee('Only a Super Admin can make or revoke');
        $this->actingAs($this->as('Office Staff'))->get(route('devices.index'))->assertOk()
            ->assertDontSee('action="' . route('devices.destroy', $device) . '"', false);

        $this->actingAs($this->as('Super Admin'))->get(route('devices.show', $device))->assertSee(route('devices.key.generate', $device));
        $this->actingAs($this->as('Super Admin'))->get(route('devices.index'))
            ->assertSee('action="' . route('devices.destroy', $device) . '"', false);
    }

    /** @return array<string, array{string}> */
    public static function rolesWithoutDeviceAccess(): array
    {
        return array_map(fn ($r) => [$r], ['Finance Officer', 'Pastor', 'HOD', 'Cell Leader', 'Data Entry', 'Usher', 'Pledge Officer', 'Member']);
    }

    /** @dataProvider rolesWithoutDeviceAccess */
    #[\PHPUnit\Framework\Attributes\DataProvider('rolesWithoutDeviceAccess')]
    public function test_other_roles_are_still_refused_the_devices(string $role): void
    {
        $device = $this->device();
        $user = $this->as($role);

        $this->actingAs($user)->get(route('devices.index'))->assertForbidden();
        $this->actingAs($user)->get(route('devices.edit', $device))->assertForbidden();
        $this->actingAs($user)->post(route('devices.reprocess', $device))->assertForbidden();
    }

    // ── services ──────────────────────────────────────────────────────

    public function test_office_staff_can_create_and_edit_a_service(): void
    {
        $office = $this->as('Office Staff');

        $this->actingAs($office)->get(route('services.create'))->assertOk();
        $this->actingAs($office)->post(route('services.store'), $this->serviceForm())->assertRedirect();
        $service = ChurchService::where('name', 'Joint Service')->firstOrFail();
        $this->assertSame($office->id, $service->created_by);

        $this->actingAs($office)->get(route('services.edit', $service))->assertOk();
        $this->actingAs($office)->put(route('services.update', $service), $this->serviceForm(['name' => 'Second Service']))->assertRedirect(route('services.show', $service));
        $this->assertSame('Second Service', $service->fresh()->name);
    }

    public function test_office_staff_cannot_delete_a_service_and_its_attendance_stays(): void
    {
        $service = $this->service();
        $member = Member::create(['first_name' => 'A', 'last_name' => 'B']);
        AttendanceLog::create(['church_service_id' => $service->id, 'member_id' => $member->id, 'status' => 'Present', 'check_in_time' => now()]);

        $this->actingAs($this->as('Office Staff'))->delete(route('services.destroy', $service))->assertForbidden();

        $this->assertNotNull(ChurchService::find($service->id));
        $this->assertSame(1, AttendanceLog::count());
    }

    public function test_super_admin_pastor_and_hod_can_still_create_edit_and_delete_services(): void
    {
        foreach (['Super Admin', 'Pastor', 'HOD'] as $role) {
            $user = $this->as($role);
            $service = $this->service();

            $this->actingAs($user)->get(route('services.create'))->assertOk();
            $this->actingAs($user)->get(route('services.edit', $service))->assertOk();
            $this->actingAs($user)->delete(route('services.destroy', $service))->assertRedirect(route('services.index'));
            $this->assertNull(ChurchService::find($service->id), $role);
        }
    }

    /** @return array<string, array{string}> */
    public static function rolesWithoutServiceAccess(): array
    {
        return array_map(fn ($r) => [$r], ['Finance Officer', 'Cell Leader', 'Data Entry', 'Usher', 'Pledge Officer', 'Member']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('rolesWithoutServiceAccess')]
    public function test_other_roles_are_still_refused_creating_editing_or_deleting_services(string $role): void
    {
        $service = $this->service();
        $user = $this->as($role);

        $this->actingAs($user)->get(route('services.create'))->assertForbidden();
        $this->actingAs($user)->post(route('services.store'), $this->serviceForm())->assertForbidden();
        $this->actingAs($user)->put(route('services.update', $service), $this->serviceForm())->assertForbidden();
        $this->actingAs($user)->delete(route('services.destroy', $service))->assertForbidden();
        $this->assertSame(1, ChurchService::count());
    }

    // ── sidebar and buttons ───────────────────────────────────────────

    public function test_the_devices_link_shows_only_to_holders_of_the_permission(): void
    {
        $link = 'href="' . route('devices.index') . '"';

        $this->actingAs($this->as('Office Staff'))->get(route('services.index'))->assertSee($link, false);
        $this->actingAs($this->as('Super Admin'))->get(route('services.index'))->assertSee($link, false);
        $this->actingAs($this->as('Pastor'))->get(route('services.index'))->assertOk()->assertDontSee($link, false);
        $this->actingAs($this->as('Usher'))->get(route('services.index'))->assertOk()->assertDontSee($link, false);
    }

    public function test_service_buttons_follow_the_permissions(): void
    {
        $service = $this->service();
        $delete = 'action="' . route('services.destroy', $service) . '"';
        $edit = 'href="' . route('services.edit', $service) . '"';

        $office = $this->actingAs($this->as('Office Staff'))->get(route('services.index'))->assertOk();
        $office->assertSee(route('services.create'))->assertSee($edit, false)->assertDontSee($delete, false);

        $usher = $this->actingAs($this->as('Usher'))->get(route('services.index'))->assertOk();
        $usher->assertDontSee(route('services.create'))->assertDontSee($edit, false)->assertDontSee($delete, false);

        $pastor = $this->actingAs($this->as('Pastor'))->get(route('services.index'))->assertOk();
        $pastor->assertSee($edit, false)->assertSee($delete, false);
    }
}
