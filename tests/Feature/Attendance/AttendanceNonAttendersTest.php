<?php

namespace Tests\Feature\Attendance;

use App\Models\AttendanceLog;
use App\Models\ChurchService;
use App\Models\Member;
use App\Services\Attendance\AttendanceLogList;
use App\Services\Attendance\AttendanceReports;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Who counts as "Did not attend" and "Missed after attending before", per day. */
class AttendanceNonAttendersTest extends TestCase
{
    use RefreshDatabase;

    private const DNA = 'did_not_attend';

    private const MISSED = 'missed_after_attending';

    private ChurchService $earlier;
    private ChurchService $first;
    private ChurchService $second;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-15 09:00:00'));

        $this->earlier = $this->service('Earlier Sunday', '2026-11-29');
        $this->first   = $this->service('First Service', '2026-12-06');
        $this->second  = $this->service('Second Service', '2026-12-06');

        // Somebody came on the day, so the day has data.
        $this->mark($this->member('Came'), $this->first, 'Present');
    }

    private function service(string $name, string $date, string $status = 'Completed'): ChurchService
    {
        return ChurchService::create(['name' => $name, 'service_date' => $date, 'start_time' => '08:00', 'status' => $status]);
    }

    private function member(string $first, array $with = []): Member
    {
        return Member::create($with + ['first_name' => $first, 'last_name' => 'Person']);
    }

    private function mark(Member $member, ChurchService $service, string $status): AttendanceLog
    {
        return AttendanceLog::create(['church_service_id' => $service->id, 'member_id' => $member->id, 'status' => $status]);
    }

    private function list(array $statuses = [self::DNA], array $with = []): AttendanceLogList
    {
        return AttendanceLogList::from($with + ['status' => $statuses, 'from' => '2026-12-06', 'to' => '2026-12-06']);
    }

    /** name => status, in list order. */
    private function who(AttendanceLogList $list): array
    {
        $out = [];
        foreach ($list->rows() as $row) {
            $out[str_replace(' Person', '', $row['name'])] = $row['status'];
        }

        return $out;
    }

    // ── Did not attend ──────────────────────────────────────────────

    public function test_an_active_member_with_no_record_that_day_is_listed_even_if_never_recorded_at_all(): void
    {
        $this->member('Never');

        $this->assertSame(['Never' => 'Did not attend'], $this->who($this->list()));
    }

    public function test_someone_who_came_to_either_service_is_not_listed_whichever_service_is_chosen(): void
    {
        $this->mark($this->member('Second'), $this->second, 'Present');
        $this->mark($this->member('Late'), $this->second, 'Late');

        foreach ([$this->first, $this->second] as $service) {
            $this->assertSame([], $this->who(AttendanceLogList::from(['status' => [self::DNA], 'service_id' => $service->id])));
        }
    }

    public function test_excused_is_not_listed_even_with_an_absent_mark_at_the_other_service(): void
    {
        $this->mark($this->member('Excused'), $this->first, 'Excused');
        $both = $this->member('Both');
        $this->mark($both, $this->first, 'Excused');
        $this->mark($both, $this->second, 'Absent');

        $this->assertSame([], $this->who($this->list()));
    }

    public function test_marked_absent_is_listed_with_the_real_record(): void
    {
        $record = $this->mark($this->member('Marked'), $this->second, 'Absent');

        $list = $this->list();
        $this->assertSame(['Marked' => 'Absent'], $this->who($list));
        $this->assertSame([$record->id], $list->query()->pluck('id')->all());
    }

    public function test_marked_absent_at_one_service_but_present_at_the_other_is_not_listed(): void
    {
        $member = $this->member('Moved');
        $this->mark($member, $this->first, 'Absent');
        $this->mark($member, $this->second, 'Present');

        $this->assertSame([], $this->who($this->list()));
    }

    public function test_marked_absent_twice_is_listed_once_preferring_the_chosen_service(): void
    {
        $member = $this->member('Twice');
        $atFirst  = $this->mark($member, $this->first, 'Absent');
        $atSecond = $this->mark($member, $this->second, 'Absent');

        $this->assertSame([$atSecond->id], $this->list()->query()->pluck('id')->all());
        $this->assertSame([$atFirst->id], AttendanceLogList::from(['status' => [self::DNA], 'service_id' => $this->first->id])->query()->pluck('id')->all());
        // With Absent ticked as well, the chosen service's mark is still there once.
        $this->assertSame([$atFirst->id], AttendanceLogList::from(['status' => ['Absent', self::DNA], 'service_id' => $this->first->id])->query()->pluck('id')->all());
    }

    public function test_an_absent_mark_at_the_other_service_of_the_day_counts_for_the_chosen_service(): void
    {
        $this->mark($this->member('Elsewhere'), $this->second, 'Absent');

        $this->assertSame(['Elsewhere' => 'Absent'], $this->who(AttendanceLogList::from(['status' => [self::DNA], 'service_id' => $this->first->id])));
    }

    public function test_only_active_members_who_have_not_been_removed(): void
    {
        foreach (['Inactive', 'Transferred', 'Deceased', 'Visitor'] as $status) {
            $this->member($status, ['membership_status' => $status]);
            $this->mark($this->member("Marked{$status}", ['membership_status' => $status]), $this->first, 'Absent');
        }
        $this->member('Removed')->delete();
        $this->member('Active');

        $this->assertSame(['Active' => 'Did not attend'], $this->who($this->list()));
    }

    public function test_a_member_who_joined_after_the_day_is_not_listed_and_no_join_date_is(): void
    {
        $this->member('After', ['date_joined' => '2026-12-07']);
        $this->member('OnTheDay', ['date_joined' => '2026-12-06']);
        $this->member('NoDate', ['date_joined' => null]);

        $this->assertSame(['NoDate' => 'Did not attend', 'OnTheDay' => 'Did not attend'], $this->who($this->list()));
    }

    public function test_a_record_at_a_cancelled_service_that_day_does_not_count(): void
    {
        $this->mark($this->member('Cancelled'), $this->service('Called off', '2026-12-06', 'Cancelled'), 'Present');

        $this->assertSame(['Cancelled' => 'Did not attend'], $this->who($this->list()));
    }

    // ── Missed after attending before ───────────────────────────────

    public function test_missed_lists_only_those_who_attended_on_an_earlier_sunday(): void
    {
        $this->mark($this->member('Regular'), $this->earlier, 'Present');
        $this->mark($this->member('Latecomer'), $this->earlier, 'Late');
        $this->member('Never');
        $this->mark($this->member('OnlyAbsent'), $this->earlier, 'Absent');
        $this->mark($this->member('OnlyExcused'), $this->earlier, 'Excused');
        $this->mark($this->member('OnlyMidweek'), $this->service('Midweek', '2026-12-02'), 'Present');
        $this->mark($this->member('OnlyLater'), $this->service('Later Sunday', '2026-12-13'), 'Present');
        $this->mark($this->member('OnlyCancelled'), $this->service('Called off', '2026-11-22', 'Cancelled'), 'Present');

        $this->assertSame(['Latecomer' => 'Missed after attending before', 'Regular' => 'Missed after attending before'], $this->who($this->list([self::MISSED])));
    }

    public function test_missed_includes_a_member_marked_absent_only_if_they_attended_before(): void
    {
        $known = $this->member('Known');
        $this->mark($known, $this->earlier, 'Present');
        $this->mark($known, $this->first, 'Absent');
        $this->mark($this->member('Unknown'), $this->first, 'Absent');

        $this->assertSame(['Known' => 'Absent'], $this->who($this->list([self::MISSED])));
    }

    public function test_missed_follows_the_same_rules_as_did_not_attend(): void
    {
        $before = function (Member $member): Member {
            $this->mark($member, $this->earlier, 'Present');

            return $member;
        };

        $before($this->member('Inactive', ['membership_status' => 'Inactive']));
        $before($this->member('After', ['date_joined' => '2026-12-07']));
        $before($this->member('Removed'))->delete();
        $this->mark($before($this->member('CameSecond')), $this->second, 'Present');
        $this->mark($before($this->member('Excused')), $this->first, 'Excused');
        $before($this->member('Missing'));

        $this->assertSame(['Missing' => 'Missed after attending before'], $this->who($this->list([self::MISSED])));
    }

    public function test_with_both_ticked_each_person_is_listed_once_with_the_more_exact_label(): void
    {
        $this->mark($this->member('Regular'), $this->earlier, 'Present');
        $this->member('Never');

        $list = $this->list([self::DNA, self::MISSED]);
        $this->assertSame(['Never' => 'Did not attend', 'Regular' => 'Missed after attending before'], $this->who($list));
        $this->assertSame(2, $list->count());
    }

    public function test_missed_is_a_subset_of_did_not_attend(): void
    {
        $this->mark($this->member('Regular'), $this->earlier, 'Present');
        $this->member('Never');

        $this->assertSame([], array_diff_key($this->who($this->list([self::MISSED])), $this->who($this->list())));
    }

    public function test_missed_agrees_with_the_absentee_follow_up_report_for_the_latest_sunday(): void
    {
        foreach (['Ama', 'Kofi', 'Yaw'] as $name) {
            $this->mark($this->member($name), $this->earlier, 'Present');
        }
        $this->mark(Member::where('first_name', 'Yaw')->first(), $this->second, 'Present');
        $this->member('Never');

        $report = app(AttendanceReports::class)->absentees();
        $this->assertSame('2026-12-06', $report['sunday']);
        $this->assertEqualsCanonicalizing(
            array_map(fn ($r) => str_replace(' Person', '', $r['name']), $report['rows']),
            array_keys($this->who($this->list([self::MISSED]))),
        );
    }

    // ── one day, with data ──────────────────────────────────────────

    public function test_without_one_service_or_one_date_it_asks_for_one(): void
    {
        $this->member('Never');

        foreach ([[], ['from' => '2026-12-06'], ['to' => '2026-12-06'], ['from' => '2026-12-01', 'to' => '2026-12-06'], ['service_id' => '999999'],
            ['service_id' => (string) $this->first->id, 'from' => '2026-12-07']] as $query) {
            foreach ([self::DNA, self::MISSED] as $tick) {
                $list = AttendanceLogList::from($query + ['status' => ['Present', $tick]]);
                $this->assertSame('Choose one service or one date to see who did not attend.', $list->error(), json_encode($query));
                $this->assertSame(0, $list->count());
            }
        }
    }

    public function test_a_day_with_nothing_recorded_says_so_and_lists_nobody(): void
    {
        $this->member('Never');
        $empty = $this->service('Empty Sunday', '2026-12-13');
        $future = $this->service('Next Sunday', '2026-12-20');
        $this->mark($this->member('Early'), $future, 'Excused');
        $cancelled = $this->service('Called off', '2026-12-06', 'Cancelled');

        foreach ([
            ['service_id' => $empty->id], ['service_id' => $future->id], ['service_id' => $cancelled->id],
            ['from' => '2026-12-13', 'to' => '2026-12-13'], ['from' => '2026-12-10', 'to' => '2026-12-10'],
        ] as $query) {
            foreach ([self::DNA, self::MISSED] as $tick) {
                $list = AttendanceLogList::from($query + ['status' => [$tick]]);
                $this->assertSame('No attendance has been recorded for this day', $list->error(), json_encode($query));
                $this->assertSame([], $this->who($list));
            }
        }
    }

    public function test_without_a_non_attender_tick_no_day_is_needed(): void
    {
        $this->assertNull(AttendanceLogList::from(['status' => ['Present']])->error());
    }

    // ── with other filters, order, description ──────────────────────

    public function test_other_ticks_are_or_ed_records_first_then_non_attenders_a_to_z(): void
    {
        $this->mark($this->member('Zed'), $this->first, 'Late');
        $this->member('Yaa');
        $this->member('Akua');

        $this->assertSame(['Zed' => 'Late', 'Akua' => 'Did not attend', 'Yaa' => 'Did not attend'], $this->who($this->list(['Late', self::DNA])));
    }

    public function test_members_with_the_same_name_are_ordered_by_id(): void
    {
        $older = $this->member('Same');
        $newer = $this->member('Same');

        $ids = [];
        foreach ($this->list()->paginate(20)->items() as $row) {
            $ids[] = $row->member->id;
        }
        $this->assertSame([$older->id, $newer->id], $ids);
    }

    public function test_the_member_filter_applies_to_both_parts(): void
    {
        $akua = $this->member('Akua');
        $this->member('Yaa');
        $this->mark($this->member('Zed'), $this->first, 'Late');

        $this->assertSame(['Akua' => 'Did not attend'], $this->who($this->list(['Late', self::DNA], ['member_id' => $akua->id])));
    }

    public function test_the_description_names_both(): void
    {
        $this->assertSame('Filtered by Status: Late, Did not attend, Missed after attending before; Service date: Dec 06, 2026',
            $this->list([self::MISSED, self::DNA, 'Late'])->description());
    }

    public function test_the_service_column_names_the_service_or_says_all_services(): void
    {
        $this->member('Never');
        $this->assertSame('All services', iterator_to_array($this->list()->rows())[0]['service']);

        $this->second->update(['status' => 'Cancelled']);
        $row = iterator_to_array($this->list()->rows())[0];
        $this->assertSame(['First Service', 'Dec 06, 2026', '', ''], [$row['service'], $row['service_date'], $row['check_in'], $row['method']]);
    }

    public function test_listing_non_attenders_saves_nothing(): void
    {
        $this->member('Never');
        $before = AttendanceLog::count();

        $list = $this->list();
        $list->paginate(20);
        iterator_to_array($list->rows());

        $this->assertSame($before, AttendanceLog::count());
    }
}
