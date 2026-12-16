<?php

namespace Tests\Feature\Attendance;

use App\Models\AttendanceLog;
use App\Models\ChurchService;
use App\Models\Member;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Tests\TestCase;

class AttendanceLogExcelExportTest extends TestCase
{
    use RefreshDatabase;

    private ChurchService $sunday;
    private ChurchService $midweek;
    private Member $ama;
    private Member $kofi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-15 09:00:00'));
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->actingAs(User::factory()->create()->assignRole('Super Admin'));

        $this->sunday  = ChurchService::create(['name' => 'First Service', 'service_date' => '2026-12-06', 'start_time' => '08:00']);
        $this->midweek = ChurchService::create(['name' => 'Midweek Prayer', 'service_date' => '2026-12-09', 'start_time' => '18:00']);
        $this->ama  = Member::create(['first_name' => 'Ama', 'last_name' => 'Boateng', 'phone' => '0244000111', 'alt_phone' => '0277999888', 'emergency_contact_phone' => '0555123123']);
        $this->kofi = Member::create(['first_name' => 'Kofi', 'last_name' => 'Mensah']);

        AttendanceLog::create(['church_service_id' => $this->sunday->id, 'member_id' => $this->ama->id, 'status' => 'Present', 'check_in_method' => 'Biometric', 'check_in_time' => '2026-12-06 08:05:00', 'notes' => 'PRIVATE-NOTE']);
        AttendanceLog::create(['church_service_id' => $this->sunday->id, 'member_id' => $this->kofi->id, 'status' => 'Late', 'check_in_method' => 'Manual']);
        AttendanceLog::create(['church_service_id' => $this->midweek->id, 'member_id' => $this->ama->id, 'status' => 'Excused', 'check_in_method' => 'Auto']);
    }

    private function sheet(array $query = []): Worksheet
    {
        $response = $this->get(route('attendance.export.xlsx', $query))->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'ax') . '.xlsx';
        file_put_contents($path, $response->streamedContent());
        $book = IOFactory::load($path);
        unlink($path);

        return $book->getActiveSheet();
    }

    /** The record rows below the header row 6, each as its nine values. */
    private function rows(Worksheet $sheet): array
    {
        if ($sheet->getHighestDataRow() < 7) {
            return [];
        }

        return array_map(
            fn (array $row) => array_map(fn ($v) => (string) $v, $row),
            $sheet->rangeToArray('A7:I' . $sheet->getHighestDataRow(), '', false, false, false),
        );
    }

    public function test_with_no_filter_every_record_is_exported_with_the_agreed_columns(): void
    {
        $sheet = $this->sheet();

        $this->assertSame(['#', 'Member name', 'Member ID', 'Phone', 'Service', 'Service date', 'Status', 'Check-in time', 'Method'], $sheet->rangeToArray('A6:I6')[0]);
        $this->assertSame([
            ['1', 'Ama Boateng', $this->ama->member_id, '0244000111', 'Midweek Prayer', 'Dec 09, 2026', 'Excused', '', 'Auto'],
            ['2', 'Kofi Mensah', $this->kofi->member_id, '', 'First Service', 'Dec 06, 2026', 'Late', '', 'Manual'],
            ['3', 'Ama Boateng', $this->ama->member_id, '0244000111', 'First Service', 'Dec 06, 2026', 'Present', 'Dec 06, 2026 8:05 AM', 'Biometric'],
        ], $this->rows($sheet));
        $this->assertSame('All records', $sheet->getCell('A4')->getValue());
        $this->assertSame('A7', $sheet->getFreezePane());
    }

    public function test_the_file_holds_the_same_records_in_the_same_order_as_the_page(): void
    {
        foreach ([
            [], ['service_id' => $this->sunday->id], ['member_id' => $this->ama->id], ['status' => 'Late'],
            ['from' => '2026-12-06', 'to' => '2026-12-06'], ['from' => '2026-12-07'],
            ['service_id' => $this->sunday->id, 'member_id' => $this->ama->id, 'status' => 'Present', 'to' => '2026-12-06'],
            ['status' => 'Absent'],
        ] as $query) {
            $page = collect($this->get(route('attendance.index', $query))->viewData('logs')->items())
                ->map(fn ($log) => [$log->member->full_name, $log->churchService->name, $log->status])->all();
            $file = array_map(fn ($row) => [$row[1], $row[4], $row[6]], $this->rows($this->sheet($query)));

            $this->assertSame($page, $file, json_encode($query));
        }
    }

    public function test_the_applied_filters_are_named_in_the_file_and_marked_in_its_name(): void
    {
        $sheet = $this->sheet(['service_id' => $this->sunday->id, 'member_id' => $this->kofi->id, 'status' => 'Late', 'from' => '2026-12-06', 'to' => '2026-12-06']);
        $this->assertSame('Filtered by Service: First Service (Dec 06, 2026); Member: Kofi Mensah; Status: Late; Service date: Dec 06, 2026', $sheet->getCell('A4')->getValue());

        $this->assertStringContainsString('filename=Attendance-Records-20261215.xlsx', $this->get(route('attendance.export.xlsx'))->headers->get('content-disposition'));
        $this->assertStringContainsString('filename=Attendance-Records-20261215-filtered.xlsx', $this->get(route('attendance.export.xlsx', ['status' => 'Late']))->headers->get('content-disposition'));
    }

    public function test_the_button_carries_the_applied_filters_only(): void
    {
        $query = ['service_id' => $this->sunday->id, 'status' => ['Late']];
        $this->get(route('attendance.index', $query + ['member_id' => '', 'page' => 1, 'other' => 'x']))
            ->assertSee('href="' . e(route('attendance.export.xlsx', $query)) . '"', false);
    }

    public function test_phone_numbers_are_text_and_keep_their_leading_zero(): void
    {
        $cell = $this->sheet()->getCell('D7');
        $this->assertSame(DataType::TYPE_STRING, $cell->getDataType());
        $this->assertSame('0244000111', $cell->getValue());
    }

    public function test_names_that_look_like_formulas_are_text(): void
    {
        foreach (['=1+1', '+SUM(A1)', '-2', '@x'] as $evil) {
            $this->kofi->update(['first_name' => $evil]);
            $this->sunday->update(['name' => $evil]);
            $sheet = $this->sheet(['status' => 'Late']);

            foreach (['B7', 'E7'] as $at) {
                $this->assertSame(DataType::TYPE_STRING, $sheet->getCell($at)->getDataType(), "{$at} {$evil}");
                $this->assertStringStartsWith($evil, $sheet->getCell($at)->getValue());
            }
        }
    }

    public function test_a_removed_member_is_still_in_the_file(): void
    {
        $this->kofi->delete();
        $this->assertSame('Kofi Mensah', $this->rows($this->sheet(['status' => 'Late']))[0][1]);
    }

    public function test_other_numbers_and_notes_stay_out(): void
    {
        $all = json_encode($this->sheet()->toArray());
        foreach (['0277999888', '0555123123', 'PRIVATE-NOTE'] as $private) {
            $this->assertStringNotContainsString($private, $all);
        }
    }

    public function test_too_many_records_go_back_to_the_page_with_advice(): void
    {
        config(['attendance.log_export.excel_max_rows' => 2]);

        $this->get(route('attendance.export.xlsx'))
            ->assertRedirect(route('attendance.index'))
            ->assertSessionHasErrors(['export' => 'These are 3 records, too many for an Excel file (at most 2). Choose a service or a date range, click Filter, and export again.']);
        $this->followingRedirects()->get(route('attendance.export.xlsx'))->assertSee('too many for an Excel file');
    }

    public function test_exactly_the_limit_and_a_narrower_filter_both_download(): void
    {
        config(['attendance.log_export.excel_max_rows' => 2]);

        $this->assertCount(2, $this->rows($this->sheet(['service_id' => $this->sunday->id])));
        $this->assertCount(1, $this->rows($this->sheet(['service_id' => $this->midweek->id])));
    }

    public function test_dates_that_cannot_be_used_export_nothing(): void
    {
        foreach ([['from' => '2026-12-09', 'to' => '2026-12-06'], ['from' => '2026-02-31'], ['to' => 'sunday']] as $query) {
            $response = $this->get(route('attendance.export.xlsx', $query))->assertRedirect();
            $this->assertStringStartsWith(route('attendance.index'), $response->headers->get('location'));
        }
    }

    public function test_it_needs_view_attendance(): void
    {
        foreach (['Pastor', 'HOD', 'Cell Leader', 'Data Entry', 'Usher', 'Office Staff'] as $role) {
            $this->actingAs(User::factory()->create()->assignRole($role));
            $this->assertSame('0244000111', $this->sheet()->getCell('D7')->getValue(), $role);
        }

        $this->actingAs(User::factory()->create()->assignRole('Finance Officer'))->get(route('attendance.export.xlsx'))->assertForbidden();
        auth()->logout();
        $this->get(route('attendance.export.xlsx'))->assertRedirect(route('login'));
    }
}
