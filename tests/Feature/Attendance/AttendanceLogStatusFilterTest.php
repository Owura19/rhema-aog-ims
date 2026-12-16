<?php

namespace Tests\Feature\Attendance;

use App\Models\AttendanceLog;
use App\Models\ChurchService;
use App\Models\Member;
use App\Models\User;
use App\Services\Attendance\AttendanceLogList;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/** Several statuses can be ticked at once, on the page and in both exports. */
class AttendanceLogStatusFilterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->actingAs(User::factory()->create()->assignRole('Super Admin'));

        $service = ChurchService::create(['name' => 'First Service', 'service_date' => '2026-12-06', 'start_time' => '08:00']);
        foreach (['Present', 'Late', 'Absent', 'Excused'] as $status) {
            AttendanceLog::create(['church_service_id' => $service->id, 'member_id' => Member::create(['first_name' => $status, 'last_name' => 'Person'])->id, 'status' => $status]);
        }
    }

    private function onPage(array $query): array
    {
        return collect($this->get(route('attendance.index', $query))->assertOk()->viewData('logs')->items())->pluck('status')->sort()->values()->all();
    }

    private function inExcel(array $query): array
    {
        $path = tempnam(sys_get_temp_dir(), 'as') . '.xlsx';
        file_put_contents($path, $this->get(route('attendance.export.xlsx', $query))->assertOk()->streamedContent());
        $sheet = IOFactory::load($path)->getActiveSheet();
        unlink($path);

        $out = [];
        for ($r = 7; $r <= $sheet->getHighestDataRow(); $r++) {
            $out[] = (string) $sheet->getCell("G{$r}")->getValue();
        }
        sort($out);

        return $out;
    }

    public function test_one_status(): void
    {
        $this->assertSame(['Late'], $this->onPage(['status' => ['Late']]));
    }

    public function test_several_statuses_are_combined_with_or(): void
    {
        $this->assertSame(['Absent', 'Late', 'Present'], $this->onPage(['status' => ['Present', 'Late', 'Absent']]));
        $this->assertSame(['Excused', 'Late'], $this->onPage(['status' => ['Excused', 'Late']]));
    }

    public function test_none_ticked_is_every_record(): void
    {
        $this->assertSame(['Absent', 'Excused', 'Late', 'Present'], $this->onPage([]));
        $this->assertSame(['Absent', 'Excused', 'Late', 'Present'], $this->onPage(['status' => ['']]));
    }

    public function test_an_old_single_status_link_still_works(): void
    {
        $this->assertSame(['Late'], $this->onPage(['status' => 'Late']));
        $this->assertSame(['Late'], $this->inExcel(['status' => 'Late']));
    }

    public function test_the_excel_file_has_the_same_statuses_as_the_page(): void
    {
        $query = ['status' => ['Present', 'Excused']];
        $this->assertSame($this->onPage($query), $this->inExcel($query));
    }

    public function test_the_pdf_is_built_from_the_same_statuses(): void
    {
        $query = ['status' => ['Present', 'Excused']];
        $rows = iterator_to_array(AttendanceLogList::from($query)->rows());

        $this->assertSame($this->onPage($query), collect($rows)->pluck('status')->sort()->values()->all());
        $this->get(route('attendance.export.pdf', $query))->assertOk();
    }

    public function test_the_description_names_every_ticked_status_in_a_fixed_order(): void
    {
        $this->assertSame('Filtered by Status: Present, Late, Absent', AttendanceLogList::from(['status' => ['Absent', 'Present', 'Late', 'Late']])->description());
    }

    public function test_the_ticked_boxes_stay_ticked(): void
    {
        $html = $this->get(route('attendance.index', ['status' => ['Present', 'Absent']]))->getContent();

        preg_match_all('/<input type="checkbox" name="status\[\]" value="([^"]+)"\s+checked/', $html, $m);
        $this->assertSame(['Present', 'Absent'], $m[1]);
    }

    public function test_a_status_that_does_not_exist_lists_and_exports_nothing(): void
    {
        foreach ([['status' => 'Banana'], ['status' => ['Late', 'Banana']], ['status' => [['nested']]]] as $query) {
            $this->assertSame([], $this->onPage($query));
            foreach (['attendance.export.xlsx', 'attendance.export.pdf'] as $route) {
                $this->followingRedirects()->get(route($route, $query))->assertOk()->assertSee('One of the statuses asked for does not exist.');
            }
        }
    }
}
