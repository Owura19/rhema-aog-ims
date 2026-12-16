<?php

namespace Tests\Feature\Attendance;

use App\Models\AttendanceLog;
use App\Models\ChurchService;
use App\Models\Member;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AttendanceLogsDeleteButtonAndMethodTest extends TestCase
{
    use RefreshDatabase;

    private AttendanceLog $log;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $service = ChurchService::create(['name' => 'First Service', 'service_date' => '2026-12-06', 'start_time' => '08:00']);
        $this->log = AttendanceLog::create(['church_service_id' => $service->id, 'member_id' => Member::create(['first_name' => 'Ama', 'last_name' => 'Boateng'])->id, 'check_in_method' => 'Auto']);
    }

    private function page(string $role): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs(User::factory()->create()->assignRole($role))->get(route('attendance.index'))->assertOk();
    }

    public function test_roles_that_manage_attendance_see_the_delete_button(): void
    {
        foreach (['Super Admin', 'HOD', 'Cell Leader', 'Data Entry', 'Usher'] as $role) {
            $this->page($role)->assertSee('<th>Action</th>', false)->assertSee('Remove this record?');
        }
    }

    public function test_view_only_roles_see_neither_the_button_nor_its_column(): void
    {
        foreach (['Pastor', 'Office Staff'] as $role) {
            $this->page($role)->assertDontSee('<th>Action</th>', false)->assertDontSee('Remove this record?');
        }
    }

    public function test_each_check_in_method_is_labelled_as_itself(): void
    {
        foreach (['Auto' => 'badge-gray">Auto<', 'Manual' => 'badge-gray">Manual<', 'Biometric' => '</i> Biometric<'] as $method => $label) {
            $this->log->update(['check_in_method' => $method]);
            $response = $this->page('Super Admin')->assertSee($label, false);
            if ($method !== 'Manual') {
                $response->assertDontSee('badge-gray">Manual<', false);
            }
        }
    }
}
