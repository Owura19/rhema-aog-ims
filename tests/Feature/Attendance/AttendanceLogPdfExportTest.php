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
use Tests\TestCase;

class AttendanceLogPdfExportTest extends TestCase
{
    use RefreshDatabase;

    private ChurchService $sunday;
    private Member $ama;
    private Member $kofi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-15 09:00:00'));
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->actingAs(User::factory()->create()->assignRole('Super Admin'));

        $this->sunday = ChurchService::create(['name' => 'First Service', 'service_date' => '2026-12-06', 'start_time' => '08:00']);
        $midweek = ChurchService::create(['name' => 'Midweek Prayer', 'service_date' => '2026-12-09', 'start_time' => '18:00']);
        $this->ama  = Member::create(['first_name' => 'Ama', 'last_name' => 'Boateng', 'phone' => '0244000111', 'alt_phone' => '0277999888', 'emergency_contact_phone' => '0555123123']);
        $this->kofi = Member::create(['first_name' => 'Kofi', 'last_name' => 'Mensah']);

        AttendanceLog::create(['church_service_id' => $this->sunday->id, 'member_id' => $this->ama->id, 'status' => 'Present', 'check_in_method' => 'Biometric', 'check_in_time' => '2026-12-06 08:05:00', 'notes' => 'PRIVATE-NOTE']);
        AttendanceLog::create(['church_service_id' => $this->sunday->id, 'member_id' => $this->kofi->id, 'status' => 'Late', 'check_in_method' => 'Manual']);
        AttendanceLog::create(['church_service_id' => $midweek->id, 'member_id' => $this->ama->id, 'status' => 'Excused', 'check_in_method' => 'Auto']);
    }

    /** The PDF's own page, as HTML: what the PDF is made from. */
    private function html(array $query = []): string
    {
        $list = AttendanceLogList::from($query);

        return view('attendance.pdf.logs', [
            'columns' => AttendanceLogList::COLUMNS, 'rows' => iterator_to_array($list->rows()), 'description' => $list->description(),
            'churchName' => 'Rhema', 'generatedAt' => 'now',
        ])->render();
    }

    public function test_the_download_is_a_landscape_a4_pdf(): void
    {
        $response = $this->get(route('attendance.export.pdf'))->assertOk();

        $this->assertSame('application/pdf', $response->headers->get('content-type'));
        $this->assertStringContainsString('filename=Attendance-Records-20261215.pdf', $response->headers->get('content-disposition'));
        $this->assertStringStartsWith('%PDF', $response->getContent());
        $this->assertSame(1, preg_match('/MediaBox\s*\[\s*0(\.0+)?\s+0(\.0+)?\s+841\.89\d*\s+595\.28\d*\s*\]/', $response->getContent()));

        $this->assertStringContainsString('filename=Attendance-Records-20261215-filtered.pdf',
            $this->get(route('attendance.export.pdf', ['status' => 'Late']))->headers->get('content-disposition'));
    }

    public function test_it_holds_the_same_records_in_the_same_order_as_the_page(): void
    {
        foreach ([[], ['service_id' => $this->sunday->id], ['member_id' => $this->ama->id], ['status' => 'Late'], ['from' => '2026-12-06', 'to' => '2026-12-06'], ['status' => 'Absent']] as $query) {
            $page = collect($this->get(route('attendance.index', $query))->viewData('logs')->items())
                ->map(fn ($log) => [$log->member->full_name, $log->churchService->name, $log->status])->all();
            $pdf = array_map(fn ($r) => [$r['name'], $r['service'], $r['status']], iterator_to_array(AttendanceLogList::from($query)->rows()));

            $this->assertSame($page, $pdf, json_encode($query));
        }
    }

    public function test_it_shows_the_columns_values_phone_and_record_count(): void
    {
        $html = $this->html();

        foreach (['All records', '<th>Phone</th>', '<td>0244000111</td>', '<td>Ama Boateng</td>', '<td>Midweek Prayer</td>', '<td>Dec 06, 2026 8:05 AM</td>', '<td>Auto</td>', '3 records', 'page_text'] as $expected) {
            $this->assertStringContainsString($expected, $html);
        }
    }

    public function test_the_applied_filters_are_printed_and_only_their_records(): void
    {
        $html = $this->html(['status' => 'Late']);

        $this->assertStringContainsString('Filtered by Status: Late', $html);
        $this->assertStringContainsString('Kofi Mensah', $html);
        $this->assertStringNotContainsString('Ama Boateng', $html);
        $this->assertStringContainsString('1 record', $html);
    }

    public function test_other_numbers_and_notes_stay_out_and_names_are_escaped(): void
    {
        $this->kofi->update(['first_name' => '<b>Kofi</b>']);
        $html = $this->html();

        foreach (['0277999888', '0555123123', 'PRIVATE-NOTE', '<b>Kofi</b>'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $html);
        }
        $this->assertStringContainsString('&lt;b&gt;Kofi&lt;/b&gt; Mensah', $html);
    }

    public function test_no_records_still_makes_a_pdf(): void
    {
        $this->get(route('attendance.export.pdf', ['status' => 'Absent']))->assertOk();
        $this->assertStringContainsString('No attendance records.', $this->html(['status' => 'Absent']));
    }

    public function test_too_many_records_go_back_to_the_page_with_advice(): void
    {
        config(['attendance.log_export.pdf_max_rows' => 2]);

        $this->get(route('attendance.export.pdf'))
            ->assertRedirect(route('attendance.index'))
            ->assertSessionHasErrors(['export' => 'These are 3 records, too many for a PDF (at most 2). Choose a service or a date range, click Filter, and export again.']);
        $this->followingRedirects()->get(route('attendance.export.pdf'))->assertSee('too many for a PDF');
        $this->get(route('attendance.export.pdf', ['service_id' => $this->sunday->id]))->assertOk();   // exactly the limit
    }

    public function test_dates_that_cannot_be_used_export_nothing(): void
    {
        $response = $this->get(route('attendance.export.pdf', ['from' => '2026-12-09', 'to' => '2026-12-06']))->assertRedirect();
        $this->assertStringStartsWith(route('attendance.index'), $response->headers->get('location'));
    }

    public function test_it_needs_view_attendance(): void
    {
        $this->actingAs(User::factory()->create()->assignRole('Usher'))->get(route('attendance.export.pdf'))->assertOk();
        $this->actingAs(User::factory()->create()->assignRole('Finance Officer'))->get(route('attendance.export.pdf'))->assertForbidden();
        auth()->logout();
        $this->get(route('attendance.export.pdf'))->assertRedirect(route('login'));
    }

    public function test_the_button_carries_the_applied_filters(): void
    {
        $this->get(route('attendance.index', ['status' => 'Late']))
            ->assertSee('href="' . e(route('attendance.export.pdf', ['status' => ['Late']])) . '"', false);
    }
}
