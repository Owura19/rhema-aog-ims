<?php

namespace Tests\Feature\Attendance;

use App\Models\AttendanceLog;
use App\Models\ChurchService;
use App\Models\Member;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A member removed from the list keeps their attendance records; the pages that list them must not fail. */
class DeletedMemberAttendanceTest extends TestCase
{
    use RefreshDatabase;

    private ChurchService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->actingAs(User::factory()->create()->assignRole('Super Admin'));

        $this->service = ChurchService::create([
            'name' => 'Sunday First Service', 'service_type' => 'Sunday Service', 'service_date' => '2026-11-22',
            'start_time' => '07:00:00', 'status' => 'Completed',
        ]);
        $gone = Member::create(['first_name' => 'Removed', 'last_name' => 'Person', 'membership_status' => 'Active']);
        $kept = Member::create(['first_name' => 'Kept', 'last_name' => 'Person', 'membership_status' => 'Active']);
        foreach ([$gone, $kept] as $member) {
            AttendanceLog::create(['church_service_id' => $this->service->id, 'member_id' => $member->id, 'status' => 'Present', 'check_in_method' => 'Biometric']);
        }
        $gone->delete();
    }

    public function test_the_log_still_has_its_member_when_the_member_is_deleted(): void
    {
        $log = AttendanceLog::with('member')->whereHas('member', fn ($q) => $q->withTrashed()->where('first_name', 'Removed'))->firstOrFail();

        $this->assertSame('Removed', $log->member->first_name);
        $this->assertTrue($log->member->trashed());
    }

    public function test_the_attendance_logs_page_opens_and_marks_the_removed_member(): void
    {
        $this->get(route('attendance.index'))
            ->assertOk()
            ->assertSee('Removed Person')
            ->assertSee('removed')
            ->assertSee('Kept Person');
    }

    public function test_the_service_page_opens_and_marks_the_removed_member(): void
    {
        $this->get(route('services.show', $this->service))
            ->assertOk()
            ->assertSee('Removed Person')
            ->assertSee('removed')
            ->assertSee('Kept Person');
    }
}
