<?php

namespace Tests\Feature\Attendance;

use App\Models\AttendanceLog;
use App\Models\ChurchService;
use App\Models\Member;
use App\Services\Attendance\AttendanceLogList;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class AttendanceLogListTest extends TestCase
{
    use RefreshDatabase;

    public function test_records_saved_in_the_same_second_are_ordered_by_id_newest_first(): void
    {
        $this->travelTo(Carbon::parse('2026-12-13 09:00:00'));
        $service = ChurchService::create(['name' => 'First Service', 'service_date' => '2026-12-13', 'start_time' => '08:00']);

        $ids = [];
        for ($i = 1; $i <= 25; $i++) {
            $ids[] = AttendanceLog::create(['church_service_id' => $service->id, 'member_id' => Member::create(['first_name' => 'Same', 'last_name' => "M{$i}"])->id])->id;
        }
        rsort($ids);

        $query = fn () => AttendanceLogList::from([])->query();
        $this->assertSame($ids, $query()->pluck('id')->all());
        // Two pages together are every record once: none repeated, none skipped.
        $this->assertSame($ids, array_merge($query()->forPage(1, 20)->pluck('id')->all(), $query()->forPage(2, 20)->pluck('id')->all()));
    }
}
