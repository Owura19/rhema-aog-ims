<?php

namespace Tests\Feature\Attendance;

use App\Models\User;
use PhpOffice\PhpSpreadsheet\IOFactory;

/** The "Member record" tab, its Excel export and the Attendance card on the member page. */
class MemberRecordPageTest extends AttendanceReportsTestCase
{
    private function as(string $role): static
    {
        return $this->actingAs(User::factory()->create()->assignRole($role));
    }

    private function short(): void
    {
        config(['attendance.member.new_within' => 1, 'attendance.member.lapsed_after' => 1]);
    }

    public function test_it_lists_active_members_only_with_attended_eligible_percent_and_status(): void
    {
        $this->short();
        $html = $this->as('Usher')->get(route('attendance.reports.members'))->assertOk()->getContent();

        foreach (['Regular Tester', 'AbsentMark Tester', 'Never Tester', 'Newcomer Tester'] as $name) {
            $this->assertStringContainsString($name, $html);
        }
        foreach (['Gone Tester', 'Inactive Tester', 'VisitorKind Tester'] as $name) {
            $this->assertStringNotContainsString($name, $html);
        }
        $this->assertStringContainsString('66.7%', $html);   // AbsentMark: 2 of 3
        $this->assertStringContainsString('3 tracked Sundays', $html);
        $this->assertStringContainsString('Irregular (1)', $html);
        $this->assertStringContainsString('Regular (3)', $html);
    }

    public function test_with_the_default_rules_the_page_warns_that_everyone_is_new_while_few_sundays_are_tracked(): void
    {
        $this->as('Usher')->get(route('attendance.reports.members'))
            ->assertSee('Only 3 tracked Sundays so far', false)
            ->assertSee('counts as New until more than 4 Sundays are tracked', false);
    }

    public function test_the_page_states_the_rules_from_the_config(): void
    {
        $this->as('Usher')->get(route('attendance.reports.members'))
            ->assertSee('at least 75% of eligible Sundays (and at least 2 eligible)', false)
            ->assertSee('not on any of the last 3 tracked Sundays', false)
            ->assertSee('within the last 4 tracked Sundays', false);
    }

    public function test_it_filters_by_status_and_by_name_or_code(): void
    {
        $this->short();

        $html = $this->as('Usher')->get(route('attendance.reports.members', ['status' => 'Lapsed']))->getContent();
        $this->assertStringContainsString('MissedOne Tester', $html);
        $this->assertStringNotContainsString('Regular Tester', $html);

        $html = $this->as('Usher')->get(route('attendance.reports.members', ['q' => $this->m['A']->member_id]))->getContent();
        $this->assertStringContainsString('Regular Tester', $html);
        $this->assertStringNotContainsString('MissedOne Tester', $html);

        $this->as('Usher')->get(route('attendance.reports.members', ['status' => 'Bogus']))->assertOk()->assertSee('Regular Tester');
    }

    public function test_the_excel_export_has_the_same_rows_and_honours_the_filter(): void
    {
        $this->short();
        $response = $this->as('Office Staff')->get(route('attendance.reports.members.export', ['status' => 'Regular']));
        $response->assertOk()->assertDownload('attendance-member-record-2026-12-06.xlsx');

        $path = tempnam(sys_get_temp_dir(), 'mrx');
        file_put_contents($path, $response->streamedContent());
        $sheet = IOFactory::load($path)->getSheetByName('Member record');
        unlink($path);

        $this->assertSame(['Member code', 'Name', 'Sundays attended', 'Eligible Sundays', 'Attendance %', 'Status', 'Last attended'],
            array_map(fn ($c) => $sheet->getCell($c . '1')->getValue(), ['A', 'B', 'C', 'D', 'E', 'F', 'G']));
        $names = [];
        for ($row = 2; $sheet->getCell("B{$row}")->getValue() !== null; $row++) {
            $names[] = $sheet->getCell("B{$row}")->getValue();
            $this->assertSame('Regular', $sheet->getCell("F{$row}")->getValue());
        }
        $this->assertSame(['JoinedLate Tester', 'NoFinger Tester', 'Regular Tester'], $names);

        $this->assertEquals(3, $sheet->getCell('C4')->getValue());   // Regular: 3 of 3
        $this->assertEquals(3, $sheet->getCell('D4')->getValue());
        $this->assertEquals(100, $sheet->getCell('E4')->getValue());
        $this->assertSame('2026-12-06', $sheet->getCell('G4')->getValue());
    }

    public function test_the_member_page_has_an_attendance_card_for_those_who_may_see_attendance(): void
    {
        $this->short();
        $regular = $this->m['A'];

        $this->as('Usher')->get(route('members.show', $regular))->assertOk()
            ->assertSee('Regular')->assertSee('3 of 3 tracked Sundays (100%)', false)->assertSee('Member attendance record', false);
    }

    public function test_an_inactive_member_gets_a_note_instead_of_a_status(): void
    {
        $this->as('Usher')->get(route('members.show', $this->m['G']))->assertOk()
            ->assertSee('Only Active members are in the attendance record', false)->assertSee('Attended 2 tracked Sundays', false);
    }

    public function test_someone_without_view_attendance_does_not_see_the_card_or_the_page(): void
    {
        $this->as('Pledge Officer')->get(route('attendance.reports.members'))->assertForbidden();
        $this->as('Pledge Officer')->get(route('members.show', $this->m['A']))->assertOk()->assertDontSee('Member attendance record', false);
    }
}
