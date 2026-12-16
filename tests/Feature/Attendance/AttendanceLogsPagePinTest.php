<?php

namespace Tests\Feature\Attendance;

use App\Models\AttendanceLog;
use App\Models\ChurchService;
use App\Models\Member;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Pins what the Attendance Logs page lists (which records, in which order, with which
 * values) and how its three filters work. Written and run against the page as it was
 * before the exports were added. Cells are read by column heading.
 */
class AttendanceLogsPagePinTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private ChurchService $sunday;
    private ChurchService $midweek;
    private Member $ama;
    private Member $kofi;
    private Member $yaw;
    /** @var array<string, AttendanceLog> */
    private array $logs = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-15 09:00:00'));
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = User::factory()->create()->assignRole('Super Admin');

        $this->sunday  = ChurchService::create(['name' => 'First Service', 'service_date' => '2026-12-06', 'start_time' => '08:00']);
        $this->midweek = ChurchService::create(['name' => 'Midweek Prayer', 'service_type' => 'Midweek Service', 'service_date' => '2026-12-09', 'start_time' => '18:00']);
        $this->ama  = Member::create(['first_name' => 'Ama', 'last_name' => 'Boateng']);
        $this->kofi = Member::create(['first_name' => 'Kofi', 'last_name' => 'Mensah']);
        $this->yaw  = Member::create(['first_name' => 'Yaw', 'last_name' => 'Owusu']);

        $this->logs['ama-sunday']   = $this->log($this->sunday, $this->ama, 'Present', 'Biometric', '2026-12-06 08:05:00', 1);
        $this->logs['kofi-sunday']  = $this->log($this->sunday, $this->kofi, 'Late', 'Manual', '2026-12-06 08:40:00', 2);
        $this->logs['yaw-sunday']   = $this->log($this->sunday, $this->yaw, 'Absent', 'Manual', null, 3);
        $this->logs['ama-midweek']  = $this->log($this->midweek, $this->ama, 'Excused', 'Manual', null, 4);
        $this->logs['kofi-midweek'] = $this->log($this->midweek, $this->kofi, 'Present', 'Biometric', '2026-12-09 18:02:00', 5);
    }

    private function log(ChurchService $service, Member $member, string $status, string $method, ?string $checkIn, int $minute): AttendanceLog
    {
        $log = new AttendanceLog(['church_service_id' => $service->id, 'member_id' => $member->id, 'status' => $status, 'check_in_method' => $method, 'check_in_time' => $checkIn]);
        $log->created_at = Carbon::parse('2026-12-10 10:00:00')->addMinutes($minute);
        $log->save();

        return $log;
    }

    private function assertLists(array $keys, array $query = []): void
    {
        $response = $this->actingAs($this->admin)->get(route('attendance.index', $query))->assertOk();
        $this->assertSame(array_map(fn ($k) => $this->logs[$k]->id, $keys), collect($response->viewData('logs')->items())->pluck('id')->all());
    }

    public function test_with_no_filter_every_record_is_listed_newest_first(): void
    {
        $this->assertLists(['kofi-midweek', 'ama-midweek', 'yaw-sunday', 'kofi-sunday', 'ama-sunday']);
    }

    public function test_the_service_filter(): void
    {
        $this->assertLists(['yaw-sunday', 'kofi-sunday', 'ama-sunday'], ['service_id' => $this->sunday->id]);
    }

    public function test_the_member_filter(): void
    {
        $this->assertLists(['ama-midweek', 'ama-sunday'], ['member_id' => $this->ama->id]);
    }

    public function test_the_status_filter(): void
    {
        $this->assertLists(['kofi-midweek', 'ama-sunday'], ['status' => 'Present']);
    }

    public function test_the_filters_combine_and_empty_ones_are_ignored(): void
    {
        $this->assertLists(['kofi-sunday'], ['service_id' => $this->sunday->id, 'member_id' => $this->kofi->id, 'status' => 'Late']);
        $this->assertLists([], ['service_id' => $this->sunday->id, 'member_id' => $this->kofi->id, 'status' => 'Present']);
        $this->assertLists(['ama-midweek', 'ama-sunday'], ['service_id' => '', 'member_id' => $this->ama->id, 'status' => '']);
    }

    public function test_each_row_shows_these_values(): void
    {
        $this->yaw->delete();   // a removed member keeps their records
        $html = $this->actingAs($this->admin)->get(route('attendance.index'))->assertOk()->getContent();

        $text = fn (string $cell) => trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($cell))));
        preg_match_all('/<th[^>]*>(.*?)<\/th>/s', $html, $th);
        $at = array_flip(array_map($text, $th[1]));
        preg_match('/<tbody>(.*?)<\/tbody>/s', $html, $body);
        preg_match_all('/<tr[^>]*>(.*?)<\/tr>/s', $body[1], $trs);

        $rows = array_map(function (string $tr) use ($text, $at) {
            preg_match_all('/<td[^>]*>(.*?)<\/td>/s', $tr, $td);

            return array_map(fn ($heading) => $text($td[1][$at[$heading]]), ['Member', 'Service', 'Status', 'Check-in Time', 'Method']);
        }, $trs[1]);

        $this->assertSame([
            ['K Kofi Mensah ' . $this->kofi->member_id, 'Midweek Prayer Dec 09, 2026', 'Present', 'Dec 09, 2026 6:02 PM', 'Biometric'],
            ['A Ama Boateng ' . $this->ama->member_id, 'Midweek Prayer Dec 09, 2026', 'Excused', '—', 'Manual'],
            ['Y Yaw Owusu removed ' . $this->yaw->member_id, 'First Service Dec 06, 2026', 'Absent', '—', 'Manual'],
            ['K Kofi Mensah ' . $this->kofi->member_id, 'First Service Dec 06, 2026', 'Late', 'Dec 06, 2026 8:40 AM', 'Manual'],
            ['A Ama Boateng ' . $this->ama->member_id, 'First Service Dec 06, 2026', 'Present', 'Dec 06, 2026 8:05 AM', 'Biometric'],
        ], $rows);
    }

    public function test_the_page_shows_twenty_records_at_a_time_and_counts_them_all(): void
    {
        for ($i = 1; $i <= 20; $i++) {
            $this->log($this->sunday, Member::create(['first_name' => 'Extra', 'last_name' => "M{$i}"]), 'Present', 'Manual', null, 10 + $i);
        }

        $logs = $this->actingAs($this->admin)->get(route('attendance.index'))->assertOk()->viewData('logs');
        $this->assertCount(20, $logs->items());
        $this->assertSame(25, $logs->total());
    }
}
