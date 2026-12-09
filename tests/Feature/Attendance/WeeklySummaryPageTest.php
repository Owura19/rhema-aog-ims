<?php

namespace Tests\Feature\Attendance;

use App\Models\User;

/** The "Weekly summary" tab of Att. Reports. */
class WeeklySummaryPageTest extends AttendanceReportsTestCase
{
    private function as(string $role): static
    {
        return $this->actingAs(User::factory()->create()->assignRole($role));
    }

    public function test_it_shows_each_sunday_with_the_unique_people_and_the_joint_flag(): void
    {
        $html = $this->as('Usher')->get(route('attendance.reports.weekly'))->assertOk()->getContent();

        $this->assertStringContainsString('Weekly summary', $html);
        $this->assertStringContainsString('Sun, Dec 06, 2026', $html);
        $this->assertStringContainsString('Joint Sunday', $html);
        $this->assertMatchesRegularExpression('/font-weight:800[^>]*>\s*6\s*</', $html);   // 6 Dec: 6 unique people
        $this->assertMatchesRegularExpression('/font-weight:800[^>]*>\s*8\s*</', $html);   // 22 Nov: 8, not the 9 check-ins
        $this->assertDoesNotMatchRegularExpression('/font-weight:800[^>]*>\s*9\s*</', $html);
    }

    public function test_a_sunday_with_no_records_says_no_data_and_a_future_sunday_is_absent(): void
    {
        $this->as('Usher')->get(route('attendance.reports.weekly'))
            ->assertSee('no data (2 services, no attendance recorded yet)')
            ->assertDontSee('Dec 13, 2026');
    }

    public function test_it_carries_the_two_notes(): void
    {
        $this->as('Usher')->get(route('attendance.reports.weekly'))
            ->assertSee('approximate', false)
            ->assertSee('09:00 and 09:29', false)
            ->assertSee("The day's unique people is the reliable figure", false)
            ->assertSee('Visitors without a member record, and members without a fingerprint ID', false);
    }

    public function test_the_number_of_sundays_can_be_chosen_and_a_wrong_value_falls_back(): void
    {
        $this->as('Usher')->get(route('attendance.reports.weekly', ['weeks' => 4]))
            ->assertSee('Sun, Dec 06, 2026')->assertSee('Sun, Nov 15, 2026')->assertDontSee('Nov 08, 2026');

        $this->as('Usher')->get(route('attendance.reports.weekly', ['weeks' => 999]))
            ->assertSee('Nov 08, 2026');   // the default, 8 Sundays
    }

    public function test_the_tab_bar_is_on_the_old_report_too(): void
    {
        $this->as('Usher')->get(route('attendance.report'))
            ->assertOk()->assertSee('Last 12 services')->assertSee('Weekly summary');
    }

    public function test_only_people_who_may_view_attendance_can_open_it(): void
    {
        $this->as('Member')->get(route('attendance.reports.weekly'))->assertForbidden();
        $this->as('Finance Officer')->get(route('attendance.reports.weekly'))->assertForbidden();
        $this->as('Office Staff')->get(route('attendance.reports.weekly'))->assertOk();
    }

    public function test_a_guest_is_sent_to_log_in(): void
    {
        $this->get(route('attendance.reports.weekly'))->assertRedirect(route('login'));
    }
}
