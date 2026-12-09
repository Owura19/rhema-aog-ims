<?php

namespace Tests\Feature\Attendance;

use App\Models\AttendanceLog;
use App\Models\ChurchService;
use App\Services\Attendance\AttendanceReports;
use Illuminate\Support\Collection;

/** The rules of the four reports (App\Services\Attendance\AttendanceReports) on the shared fixture. */
class AttendanceReportsTest extends AttendanceReportsTestCase
{
    private function reports(): AttendanceReports
    {
        return app(AttendanceReports::class);
    }

    /** @return array<string, array> the weekly rows by date */
    private function weekly(int $weeks = 8): array
    {
        return collect($this->reports()->weekly($weeks)['sundays'])->keyBy('date')->all();
    }

    // ── weekly summary ─────────────────────────────────────────────────

    public function test_only_past_uncancelled_sundays_with_services_are_listed_newest_first(): void
    {
        $dates = array_keys($this->weekly());

        // not 13 Dec (future), nor 25 Nov (a Wednesday); the cancelled special service adds no Sunday
        $this->assertSame(['2026-12-06', '2026-11-29', '2026-11-22', '2026-11-15', '2026-11-08'], $dates);
    }

    public function test_a_day_counts_unique_people_never_the_sum_of_its_services(): void
    {
        $day = $this->weekly()['2026-11-22'];

        // First 7 + Second 1 + Youth Rally 1 = 9 check-ins, but the one person on two services is one person
        $this->assertSame(8, $day['unique']);
        $this->assertSame(7, $day['slots']['first']['present']);
        $this->assertSame(1, $day['slots']['second']['present']);
        $this->assertSame(1, $day['other'][0]['present']);
        $this->assertSame('Youth Rally', $day['other'][0]['name']);
    }

    public function test_on_time_and_late_are_split_and_absent_marks_are_not_counted(): void
    {
        $first = $this->weekly()['2026-11-22']['slots']['first'];
        $this->assertSame(6, $first['on_time']);
        $this->assertSame(1, $first['late']);   // member I

        $day = $this->weekly()['2026-11-29'];
        $this->assertSame(5, $day['unique']);    // A, F, G, H, M: D's Absent mark and the cancelled service do not count
        $this->assertSame(4, $day['slots']['first']['present']);
        $this->assertSame(1, $day['slots']['second']['present']);
    }

    public function test_a_joint_sunday_is_flagged_and_has_one_service(): void
    {
        $day = $this->weekly()['2026-12-06'];

        $this->assertTrue($day['joint']);
        $this->assertSame(1, $day['services']);
        $this->assertNull($day['slots']['first']);
        $this->assertNull($day['slots']['second']);
        $this->assertSame(['present' => 6, 'on_time' => 5, 'late' => 1, 'logs' => 6, 'services' => 1], $day['slots']['joint']);
        $this->assertSame(6, $day['unique']);   // includes the Visitor-status member; the Visitor row has no record

        $this->assertFalse($this->weekly()['2026-11-22']['joint']);
    }

    public function test_a_sunday_with_services_but_no_records_is_no_data_not_zero(): void
    {
        $weekly = $this->weekly();

        $this->assertTrue($weekly['2026-11-15']['no_data']);
        $this->assertTrue($weekly['2026-11-08']['no_data']);
        $this->assertFalse($weekly['2026-11-22']['no_data']);
    }

    public function test_services_are_placed_in_slots_by_name_then_words_then_start_time(): void
    {
        $day = $this->weekly()['2026-11-08'];   // "Sunday Service" at 07:00 and "2nd Service" at 10:00

        $this->assertSame(1, $day['slots']['first']['services']);    // by start time
        $this->assertSame(1, $day['slots']['second']['services']);   // by the word "2nd"
        $this->assertSame([], $day['other']);
    }

    public function test_status_completed_is_not_needed(): void
    {
        ChurchService::query()->update(['status' => 'Scheduled']);

        $this->assertSame(8, $this->weekly()['2026-11-22']['unique']);
    }

    public function test_the_number_of_weeks_limits_the_list(): void
    {
        $this->assertSame(['2026-12-06', '2026-11-29'], array_keys($this->weekly(2)));
    }

    public function test_a_service_is_read_by_its_own_date_and_a_removed_member_still_counts(): void
    {
        // member C was removed from the list after attending on 22 Nov: the person still came
        $this->assertSame(8, $this->weekly()['2026-11-22']['unique']);
        $this->assertSame(1, AttendanceLog::where('member_id', $this->m['C']->id)->count());
    }

    // ── trend ──────────────────────────────────────────────────────────

    public function test_the_trend_runs_oldest_first_with_the_change_on_the_sunday_before(): void
    {
        $rows = collect($this->reports()->trend(8))->keyBy('date');

        $this->assertSame(['2026-11-08', '2026-11-15', '2026-11-22', '2026-11-29', '2026-12-06'], $rows->keys()->all());
        $this->assertNull($rows['2026-11-22']['change']);                // the Sunday before has no data
        $this->assertNull($rows['2026-11-15']['change']);
        $this->assertSame(-3, $rows['2026-11-29']['change']);            // 8 -> 5
        $this->assertSame(-37.5, $rows['2026-11-29']['change_percent']);
        $this->assertSame(1, $rows['2026-12-06']['change']);             // 5 -> 6
        $this->assertSame(20.0, $rows['2026-12-06']['change_percent']);
        $this->assertTrue($rows['2026-12-06']['joint']);
        $this->assertTrue($rows['2026-11-15']['no_data']);
    }

    // ── absentee follow-up ─────────────────────────────────────────────

    public function test_the_absentee_list_is_active_members_who_attended_before_and_missed_the_latest_sunday(): void
    {
        $list = $this->reports()->absentees();
        $names = collect($list['rows'])->pluck('name')->all();

        $this->assertSame('2026-12-06', $list['sunday']);
        // most missed first, then by name
        $this->assertSame(['MissedTwo Tester', 'OtherService Tester', 'TwoServices Tester', 'MissedOne Tester'], $names);
        // not: the removed member, the Inactive member, someone who never came, the Absent mark that came on 6 Dec,
        // the member whose only record is on a cancelled service, the Visitor-status member
        foreach (['Gone', 'Inactive', 'Never', 'AbsentMark', 'CancelledOnly', 'VisitorKind', 'Regular'] as $first) {
            $this->assertNotContains("{$first} Tester", $names);
        }
    }

    public function test_missed_in_a_row_counts_back_from_the_latest_sunday(): void
    {
        $rows = collect($this->reports()->absentees()['rows'])->keyBy('name');

        $this->assertSame(1, $rows['MissedOne Tester']['missed']);   // came 29 Nov
        $this->assertSame(2, $rows['MissedTwo Tester']['missed']);   // came 22 Nov only
        $this->assertSame(['MissedTwo Tester', 'OtherService Tester', 'TwoServices Tester'], collect($this->reports()->absentees()['two_or_more'])->pluck('name')->all());
    }

    public function test_the_absentee_row_has_phones_active_cell_groups_and_the_last_date(): void
    {
        $row = collect($this->reports()->absentees()['rows'])->firstWhere('name', 'MissedOne Tester');

        $this->assertSame('0240000001', $row['phone']);
        $this->assertSame('0200000001', $row['alt_phone']);
        $this->assertSame('Joy Cell', $row['cell_groups']);   // the Inactive membership of "Old Cell" is left out
        $this->assertSame('2026-11-29', $row['last']);
        $this->assertSame($this->m['H']->member_id, $row['member_id']);
    }

    public function test_with_one_tracked_sunday_nobody_can_have_missed_it(): void
    {
        AttendanceLog::whereHas('churchService', fn ($q) => $q->where('service_date', '!=', '2026-12-06'))->delete();

        $this->assertSame([], $this->reports()->absentees()['rows']);
    }

    // ── member record ──────────────────────────────────────────────────

    /** @return array<string, array> the member record rows by first name */
    private function record(): array
    {
        return collect($this->reports()->memberRecord()['rows'])->keyBy(fn ($r) => explode(' ', $r['name'])[0])->all();
    }

    private function figures(array $row): array
    {
        return array_intersect_key($row, array_flip(['attended', 'eligible', 'percent', 'status', 'last']));
    }

    public function test_the_member_record_covers_only_active_non_removed_members(): void
    {
        $this->assertEqualsCanonicalizing(
            ['Regular', 'TwoServices', 'AbsentMark', 'NoFinger', 'MissedOne', 'MissedTwo', 'Never', 'Newcomer', 'JoinedLate', 'OtherService', 'CancelledOnly'],
            array_keys($this->record())
        );
        $this->assertSame(3, $this->reports()->memberRecord()['tracked']);
    }

    public function test_with_the_default_rules_everyone_who_has_attended_is_new_while_only_three_sundays_exist(): void
    {
        $record = $this->record();

        // New = first attendance within the last 4 tracked Sundays, and there are only 3
        $this->assertSame('New', $record['Regular']['status']);
        $this->assertSame('New', $record['MissedTwo']['status']);
        $this->assertSame('No record', $record['Never']['status']);
        $this->assertSame('No record', $record['CancelledOnly']['status']);
    }

    public function test_the_four_statuses_with_a_short_new_and_lapsed_window(): void
    {
        config(['attendance.member.new_within' => 1, 'attendance.member.lapsed_after' => 1]);
        $record = $this->record();

        $this->assertSame(['attended' => 3, 'eligible' => 3, 'percent' => 100.0, 'status' => 'Regular', 'last' => '2026-12-06'], $this->figures($record['Regular']));
        $this->assertSame('Irregular', $record['AbsentMark']['status']);   // 22 Nov and 6 Dec of 3: 66.7%
        $this->assertSame(66.7, $record['AbsentMark']['percent']);
        $this->assertSame('Lapsed', $record['TwoServices']['status']);
        $this->assertSame('Lapsed', $record['MissedOne']['status']);
        $this->assertSame('Lapsed', $record['OtherService']['status']);
        $this->assertSame('New', $record['Newcomer']['status']);
        $this->assertSame('No record', $record['Never']['status']);
    }

    public function test_eligible_sundays_start_at_date_joined_or_first_attendance(): void
    {
        config(['attendance.member.new_within' => 1, 'attendance.member.lapsed_after' => 1]);
        $record = $this->record();

        // JoinedLate (date_joined 29 Nov) has 2 eligible Sundays and came to both; NoFinger's first record is 29 Nov
        $this->assertSame(['attended' => 2, 'eligible' => 2, 'percent' => 100.0, 'status' => 'Regular', 'last' => '2026-12-06'], $this->figures($record['JoinedLate']));
        $this->assertSame(2, $record['NoFinger']['eligible']);
        $this->assertSame('Regular', $record['NoFinger']['status']);
    }

    public function test_exactly_75_percent_is_regular_and_below_is_irregular(): void
    {
        config(['attendance.member.new_within' => 1, 'attendance.member.lapsed_after' => 4]);
        $tracked = new Collection(['2026-11-01', '2026-11-08', '2026-11-15', '2026-11-22']);

        $this->assertSame('Regular', $this->reports()->record(['2026-11-01', '2026-11-15', '2026-11-22'], null, $tracked)['status']);   // 3 of 4
        $this->assertSame('Irregular', $this->reports()->record(['2026-11-01', '2026-11-22'], null, $tracked)['status']);               // 2 of 4
    }

    public function test_a_window_counts_only_the_latest_tracked_sundays(): void
    {
        config(['attendance.member.new_within' => 1, 'attendance.member.lapsed_after' => 4, 'attendance.member.window' => 2]);
        $tracked = new Collection(['2026-11-01', '2026-11-08', '2026-11-15', '2026-11-22']);

        $record = $this->reports()->record(['2026-11-01', '2026-11-08', '2026-11-22'], null, $tracked);

        $this->assertSame(['attended' => 1, 'eligible' => 2, 'percent' => 50.0], array_intersect_key($record, array_flip(['attended', 'eligible', 'percent'])));
        $this->assertSame('Irregular', $record['status']);
    }

    // ── headlines ──────────────────────────────────────────────────────

    public function test_the_headline_numbers(): void
    {
        $headlines = $this->reports()->headlines(4);

        $this->assertSame(['2026-12-06' => 6, '2026-11-29' => 5, '2026-11-22' => 8, '2026-11-15' => 0],
            collect($headlines['sundays'])->pluck('unique', 'date')->all());
        $this->assertSame(['sunday' => '2026-12-06', 'missed_latest' => 4, 'two_or_more' => 3], $headlines['absentees']);
        $this->assertSame(11, array_sum($headlines['members']));
    }
}
