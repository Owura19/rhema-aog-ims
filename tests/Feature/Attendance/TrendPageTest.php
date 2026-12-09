<?php

namespace Tests\Feature\Attendance;

use App\Models\User;

/** The "Trend" tab of Att. Reports. */
class TrendPageTest extends AttendanceReportsTestCase
{
    private function page(array $query = [])
    {
        return $this->actingAs(User::factory()->create()->assignRole('Usher'))->get(route('attendance.reports.trend', $query));
    }

    public function test_it_shows_unique_people_and_the_change_against_the_sunday_before(): void
    {
        $html = $this->page()->assertOk()->getContent();

        $this->assertStringContainsString('Sun, Dec 06, 2026', $html);
        $this->assertStringContainsString('Joint Sunday (1 service)', $html);
        $this->assertStringContainsString('+1', $html);        // 5 -> 6
        $this->assertStringContainsString('+20% ', $html);
        $this->assertStringContainsString('-3', $html);        // 8 -> 5
        $this->assertStringContainsString('-37.5%', $html);
    }

    public function test_a_sunday_with_no_records_says_no_data_and_has_no_change(): void
    {
        $html = $this->page()->getContent();

        $this->assertSame(2, substr_count($html, 'no data</td>'));   // 8 Nov and 15 Nov
        $this->assertStringNotContainsString('Dec 13, 2026', $html);
    }

    public function test_it_explains_that_late_is_not_compared_and_that_unique_people_are_counted(): void
    {
        $this->page()->assertSee('unique people', false)->assertSee('Late counts are not compared', false);
    }

    public function test_the_number_of_sundays_can_be_chosen(): void
    {
        $this->page(['weeks' => 4])->assertSee('Nov 15, 2026')->assertDontSee('Nov 08, 2026');
    }

    public function test_it_is_open_to_whoever_may_view_attendance_only(): void
    {
        $this->actingAs(User::factory()->create()->assignRole('Member'))->get(route('attendance.reports.trend'))->assertForbidden();
    }
}
