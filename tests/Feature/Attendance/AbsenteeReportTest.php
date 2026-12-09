<?php

namespace Tests\Feature\Attendance;

use App\Models\User;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\DataProvider;

/** The "Absentee follow-up" tab, its Excel export and who may open them. */
class AbsenteeReportTest extends AttendanceReportsTestCase
{
    private function as(string $role): static
    {
        return $this->actingAs(User::factory()->create()->assignRole($role));
    }

    public static function allowed(): array
    {
        return ['Super Admin' => ['Super Admin'], 'Pastor' => ['Pastor'], 'HOD' => ['HOD'], 'Cell Leader' => ['Cell Leader']];
    }

    public static function refused(): array
    {
        return ['Usher' => ['Usher'], 'Data Entry' => ['Data Entry'], 'Office Staff' => ['Office Staff'], 'Finance Officer' => ['Finance Officer'], 'Member' => ['Member']];
    }

    #[DataProvider('allowed')]
    public function test_pastor_hod_cell_leader_and_super_admin_may_open_it_and_export_it(string $role): void
    {
        $this->as($role)->get(route('attendance.reports.absentees'))->assertOk();
        $this->as($role)->get(route('attendance.reports.absentees.export'))->assertOk();
    }

    #[DataProvider('refused')]
    public function test_everyone_else_is_refused_even_with_view_attendance(string $role): void
    {
        $this->as($role)->get(route('attendance.reports.absentees'))->assertForbidden();
        $this->as($role)->get(route('attendance.reports.absentees.export'))->assertForbidden();
    }

    public function test_the_tab_is_shown_only_to_those_who_may_open_it(): void
    {
        $this->as('Pastor')->get(route('attendance.reports.weekly'))->assertSee('Absentee follow-up');
        $this->as('Usher')->get(route('attendance.reports.weekly'))->assertOk()->assertDontSee('Absentee follow-up');
    }

    public function test_it_lists_those_who_attended_before_and_missed_the_latest_sunday(): void
    {
        $html = $this->as('Pastor')->get(route('attendance.reports.absentees'))->assertOk()->getContent();

        $this->assertStringContainsString('Sun, Dec 06, 2026', $html);
        foreach (['MissedOne Tester', 'MissedTwo Tester', 'TwoServices Tester', 'OtherService Tester'] as $name) {
            $this->assertStringContainsString($name, $html);
        }
        // the removed member, the Inactive and Visitor-status members, the one who never came, and those who came on 6 Dec
        foreach (['Gone Tester', 'Inactive Tester', 'VisitorKind Tester', 'Never Tester', 'Regular Tester', 'AbsentMark Tester', 'CancelledOnly Tester'] as $name) {
            $this->assertStringNotContainsString($name, $html);
        }
        $this->assertStringContainsString('0240000001', $html);
        $this->assertStringContainsString('0200000001', $html);
        $this->assertStringContainsString('Joy Cell', $html);
        $this->assertStringNotContainsString('Old Cell', $html);
        $this->assertStringContainsString('Nov 29, 2026', $html);   // MissedOne's last attendance
        $this->assertStringContainsString('Missed the latest Sunday (4)', $html);
        $this->assertStringContainsString('Missed 2 or more in a row (3)', $html);
    }

    public function test_the_missed_two_or_more_view_leaves_out_those_who_missed_one(): void
    {
        $html = $this->as('Pastor')->get(route('attendance.reports.absentees', ['view' => 'streak']))->getContent();

        $this->assertStringContainsString('MissedTwo Tester', $html);
        $this->assertStringNotContainsString('MissedOne Tester', $html);
    }

    public function test_with_fewer_than_two_tracked_sundays_it_says_there_is_not_enough_attendance(): void
    {
        \App\Models\AttendanceLog::whereHas('churchService', fn ($q) => $q->where('service_date', '!=', '2026-12-06'))->delete();

        $this->as('Pastor')->get(route('attendance.reports.absentees'))->assertOk()->assertSee('Not enough attendance yet');
    }

    public function test_the_excel_export_has_both_views_with_phones_kept_as_text(): void
    {
        $response = $this->as('HOD')->get(route('attendance.reports.absentees.export'));
        $response->assertOk()->assertDownload('attendance-follow-up-2026-12-06.xlsx');

        $path = tempnam(sys_get_temp_dir(), 'afx');
        file_put_contents($path, $response->streamedContent());
        $book = IOFactory::load($path);
        unlink($path);

        $all = $book->getSheetByName('Missed latest Sunday');
        $this->assertSame(['Member code', 'Name', 'Phone', 'Alt phone', 'Cell groups', 'Last attended', 'Sundays missed in a row'],
            array_map(fn ($c) => $all->getCell($c . '1')->getValue(), ['A', 'B', 'C', 'D', 'E', 'F', 'G']));
        $this->assertSame('MissedTwo Tester', $all->getCell('B2')->getValue());   // most missed first, then by name
        $this->assertSame('MissedOne Tester', $all->getCell('B5')->getValue());
        $this->assertNull($all->getCell('B6')->getValue());                       // 4 rows
        $this->assertSame('0240000001', $all->getCell('C5')->getValue());
        $this->assertSame('0200000001', $all->getCell('D5')->getValue());
        $this->assertSame('Joy Cell', $all->getCell('E5')->getValue());
        $this->assertSame('2026-11-29', $all->getCell('F5')->getValue());
        $this->assertEquals(1, $all->getCell('G5')->getValue());

        $streak = $book->getSheetByName('Missed 2 or more');
        $this->assertSame('MissedTwo Tester', $streak->getCell('B2')->getValue());
        $this->assertNull($streak->getCell('B5')->getValue());                    // 3 rows
    }

    public function test_a_guest_is_sent_to_log_in(): void
    {
        $this->get(route('attendance.reports.absentees'))->assertRedirect(route('login'));
    }
}
