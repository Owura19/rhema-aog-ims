<?php

namespace Tests\Feature\Attendance;

use App\Models\AttendanceLog;
use App\Models\ChurchService;
use App\Models\Member;
use App\Models\User;
use App\Services\Attendance\AttendanceLogList;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/** "Did not attend" and "Missed after attending before" on the page and in both exports. */
class AttendanceNonAttendersPageAndExportsTest extends TestCase
{
    use RefreshDatabase;

    private const DNA = 'did_not_attend';

    private const MISSED = 'missed_after_attending';

    private ChurchService $sunday;

    /** One Sunday: 15 late arrivals, then 12 members with no record, one of whom came the week before. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-15 09:00:00'));
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->actingAs(User::factory()->create()->assignRole('Super Admin'));

        $earlier      = ChurchService::create(['name' => 'Earlier Sunday', 'service_date' => '2026-11-29', 'start_time' => '08:00']);
        $this->sunday = ChurchService::create(['name' => 'First Service', 'service_date' => '2026-12-06', 'start_time' => '08:00']);

        for ($i = 1; $i <= 15; $i++) {
            AttendanceLog::create(['church_service_id' => $this->sunday->id, 'status' => 'Late',
                'member_id' => Member::create(['first_name' => 'Late', 'last_name' => sprintf('M%02d', $i)])->id]);
        }
        for ($i = 1; $i <= 12; $i++) {
            $member = Member::create(['first_name' => 'Away', 'last_name' => sprintf('M%02d', $i), 'phone' => sprintf('02440001%02d', $i)]);
            if ($i === 5) {
                AttendanceLog::create(['church_service_id' => $earlier->id, 'member_id' => $member->id, 'status' => 'Present']);
            }
        }
    }

    private function ticked(array $statuses): array
    {
        return ['status' => $statuses, 'from' => '2026-12-06', 'to' => '2026-12-06'];
    }

    /** [name, status] of every row over all pages of the screen. */
    private function onPage(array $query): array
    {
        $out  = [];
        $page = 1;
        do {
            $logs = $this->get(route('attendance.index', $query + ['page' => $page]))->assertOk()->viewData('logs');
            foreach ($logs->items() as $log) {
                $out[] = [$log->member->full_name, $log->status];
            }
        } while ($page++ < $logs->lastPage());

        return $out;
    }

    private function inExcel(array $query): array
    {
        $path = tempnam(sys_get_temp_dir(), 'an') . '.xlsx';
        file_put_contents($path, $this->get(route('attendance.export.xlsx', $query))->assertOk()->streamedContent());
        $sheet = IOFactory::load($path)->getActiveSheet();
        unlink($path);

        $out = [];
        for ($r = 7; $r <= $sheet->getHighestDataRow(); $r++) {
            $out[] = [(string) $sheet->getCell("B{$r}")->getValue(), (string) $sheet->getCell("G{$r}")->getValue()];
        }

        return $out;
    }

    public function test_the_page_offers_all_six_tick_boxes(): void
    {
        $html = $this->get(route('attendance.index'))->assertOk()->getContent();

        preg_match_all('/<input type="checkbox" name="status\[\]" value="([^"]+)"/', $html, $m);
        $this->assertSame(['Present', 'Late', 'Absent', 'Excused', self::DNA, self::MISSED], $m[1]);
    }

    public function test_a_page_can_hold_the_last_records_and_the_first_non_attenders(): void
    {
        $query = $this->ticked(['Late', self::DNA]);

        $first = $this->get(route('attendance.index', $query))->assertOk()->viewData('logs');
        $this->assertSame(27, $first->total());
        $this->assertSame(array_merge(array_fill(0, 15, 'Late'), array_fill(0, 5, 'Did not attend')), collect($first->items())->pluck('status')->all());

        $second = $this->get(route('attendance.index', $query + ['page' => 2]))->assertOk()->viewData('logs');
        $this->assertSame(array_map(fn ($i) => sprintf('Away M%02d', $i), range(6, 12)), collect($second->items())->map(fn ($l) => $l->member->full_name)->all());
    }

    public function test_the_links_to_the_next_page_keep_the_ticks_and_the_date(): void
    {
        $logs = $this->get(route('attendance.index', $this->ticked(['Late', self::DNA])))->viewData('logs');

        parse_str(parse_url($logs->nextPageUrl(), PHP_URL_QUERY), $next);
        $this->assertSame($this->ticked(['Late', self::DNA]) + ['page' => '2'], $next);
    }

    public function test_page_excel_and_pdf_hold_the_same_rows_in_the_same_order(): void
    {
        foreach ([['Late', self::DNA], [self::DNA], [self::MISSED], [self::DNA, self::MISSED], ['Late', self::MISSED]] as $ticks) {
            $query = $this->ticked($ticks);
            $page  = $this->onPage($query);
            $pdf   = array_map(fn ($r) => [$r['name'], $r['status']], iterator_to_array(AttendanceLogList::from($query)->rows()));

            $this->assertNotSame([], $page);
            $this->assertSame($page, $this->inExcel($query), implode('+', $ticks));
            $this->assertSame($page, $pdf, implode('+', $ticks));
            $this->get(route('attendance.export.pdf', $query))->assertOk();
        }
    }

    public function test_the_second_box_lists_only_the_member_who_came_the_week_before(): void
    {
        $this->assertSame([['Away M05', 'Missed after attending before']], $this->onPage($this->ticked([self::MISSED])));
    }

    public function test_both_boxes_list_each_person_once(): void
    {
        $rows = $this->onPage($this->ticked([self::DNA, self::MISSED]));

        $this->assertCount(12, $rows);
        $this->assertCount(12, array_unique(array_column($rows, 0)));
        $this->assertSame(['Away M05'], array_column(array_values(array_filter($rows, fn ($r) => $r[1] === 'Missed after attending before')), 0));
    }

    public function test_a_row_with_no_record_has_its_phone_and_no_method_or_delete_button(): void
    {
        foreach ([self::DNA => 12, self::MISSED => 1] as $tick => $rows) {
            $html = $this->get(route('attendance.index', $this->ticked([$tick])))->assertOk()->getContent();

            $this->assertSame($rows, substr_count($html, 'class="att-phone-col" style="font-size:13px;"'));
            $this->assertStringContainsString('href="tel:0244000105"', $html);
            $this->assertStringNotContainsString('Remove this record?', $html);
            $this->assertStringNotContainsString('badge-gray">Manual<', $html);
        }
    }

    public function test_a_member_marked_absent_keeps_their_delete_button(): void
    {
        AttendanceLog::create(['church_service_id' => $this->sunday->id, 'status' => 'Absent', 'member_id' => Member::where('last_name', 'M01')->where('first_name', 'Away')->value('id')]);

        $html = $this->get(route('attendance.index', $this->ticked([self::DNA])))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'Remove this record?'));
    }

    public function test_with_no_day_chosen_the_page_asks_for_one_and_nothing_is_exported(): void
    {
        foreach ([self::DNA, self::MISSED] as $tick) {
            $query = ['status' => ['Late', $tick]];

            $response = $this->get(route('attendance.index', $query))->assertOk()
                ->assertSee('Choose one service or one date to see who did not attend.')
                ->assertDontSee('Export Excel')->assertDontSee('Export PDF');
            $this->assertSame(0, $response->viewData('logs')->total());

            foreach (['attendance.export.xlsx', 'attendance.export.pdf'] as $route) {
                $this->followingRedirects()->get(route($route, $query))->assertOk()->assertSee('Choose one service or one date to see who did not attend.');
            }
        }
    }

    public function test_a_day_with_nothing_recorded_says_so_and_nothing_is_exported(): void
    {
        ChurchService::create(['name' => 'Empty Sunday', 'service_date' => '2026-12-13', 'start_time' => '08:00']);

        foreach ([self::DNA, self::MISSED] as $tick) {
            $query = ['status' => [$tick], 'from' => '2026-12-13', 'to' => '2026-12-13'];

            $response = $this->get(route('attendance.index', $query))->assertOk()->assertSee('No attendance has been recorded for this day');
            $this->assertSame(0, $response->viewData('logs')->total());

            foreach (['attendance.export.xlsx', 'attendance.export.pdf'] as $route) {
                $this->followingRedirects()->get(route($route, $query))->assertOk()->assertSee('No attendance has been recorded for this day');
            }
        }
    }

    public function test_one_service_is_enough_without_any_dates(): void
    {
        $this->assertCount(12, $this->onPage(['status' => [self::DNA], 'service_id' => $this->sunday->id]));
    }

    public function test_the_export_limits_count_both_parts(): void
    {
        config(['attendance.log_export.excel_max_rows' => 26, 'attendance.log_export.pdf_max_rows' => 26]);
        $query = $this->ticked(['Late', self::DNA]);

        $this->get(route('attendance.export.xlsx', $query))->assertSessionHasErrors(['export' => 'These are 27 records, too many for an Excel file (at most 26). Choose a service or a date range, click Filter, and export again.']);
        $this->get(route('attendance.export.pdf', $query))->assertSessionHasErrors(['export' => 'These are 27 records, too many for a PDF (at most 26). Choose a service or a date range, click Filter, and export again.']);
        $this->assertCount(12, $this->inExcel($this->ticked([self::DNA])));
    }

    public function test_the_excel_file_names_the_ticked_boxes_and_leaves_check_in_and_method_blank(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'an') . '.xlsx';
        file_put_contents($path, $this->get(route('attendance.export.xlsx', $this->ticked([self::MISSED])))->assertOk()->streamedContent());
        $sheet = IOFactory::load($path)->getActiveSheet();
        unlink($path);

        $this->assertSame('Filtered by Status: Missed after attending before; Service date: Dec 06, 2026', $sheet->getCell('A4')->getValue());
        $this->assertSame('0244000105', $sheet->getCell('D7')->getValue());
        $this->assertSame('', (string) $sheet->getCell('H7')->getValue());
        $this->assertSame('', (string) $sheet->getCell('I7')->getValue());
    }

    public function test_every_role_that_can_open_the_page_can_use_the_boxes(): void
    {
        foreach (['Pastor', 'HOD', 'Cell Leader', 'Data Entry', 'Usher', 'Office Staff'] as $role) {
            $this->actingAs(User::factory()->create()->assignRole($role))
                ->get(route('attendance.index', $this->ticked([self::DNA])))->assertOk()->assertSee('Away M01');
        }
    }
}
