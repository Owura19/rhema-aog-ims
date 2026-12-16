<?php

namespace Tests\Feature\Attendance;

use App\Services\Attendance\AttendanceLogList;
use App\Services\Attendance\AttendanceLogPdfPages;
use Tests\TestCase;

/** The size and page layout of the Attendance Records PDF. No database. */
class AttendanceLogPdfLayoutTest extends TestCase
{
    private function rows(int $count, array $with = []): array
    {
        return array_fill(0, $count, $with + [
            'name' => 'Kwabena Mensah', 'member_id' => 'RAG-01234', 'phone' => '0244000111', 'service' => 'Sunday Second Service',
            'service_date' => 'Dec 06, 2026', 'status' => 'Present', 'check_in' => 'Dec 06, 2026 10:05 AM', 'method' => 'Biometric',
        ]);
    }

    private function html(array $rows): string
    {
        return view('attendance.pdf.logs', [
            'columns' => AttendanceLogList::COLUMNS, 'rows' => $rows, 'description' => 'All records', 'churchName' => 'Rhema', 'generatedAt' => 'now',
        ])->render();
    }

    private function sizes(array $rows): array
    {
        return array_map('count', AttendanceLogPdfPages::split($rows));
    }

    public function test_the_text_is_12px_with_10px_headings_on_a_fixed_layout(): void
    {
        $html = $this->html($this->rows(1));

        $this->assertStringContainsString('color: #1e293b; font-size: 12px;', $html);
        $this->assertStringContainsString('padding: 6px 5px; font-size: 10px;', $html);
        $this->assertStringContainsString('table-layout: fixed;', $html);
    }

    public function test_the_nine_column_widths_add_up_to_the_page(): void
    {
        preg_match_all('/th:nth-child\((\d)\) \{ width: ([\d.]+)%; \}/', $this->html($this->rows(1)), $m);

        $this->assertSame(range('1', '9'), $m[1]);
        $this->assertSame(100.0, (float) array_sum($m[2]));
    }

    public function test_seventeen_rows_on_the_first_page_and_twenty_one_after(): void
    {
        $this->assertSame([0], $this->sizes([]));
        $this->assertSame([17], $this->sizes($this->rows(17)));
        $this->assertSame([17, 1], $this->sizes($this->rows(18)));
        $this->assertSame([17, 21], $this->sizes($this->rows(38)));
        $this->assertSame([17, 21, 21, 3], $this->sizes($this->rows(62)));
    }

    public function test_an_occasional_long_name_does_not_cost_a_row(): void
    {
        $rows = $this->rows(38);
        $rows[3]['name'] = $rows[25]['name'] = 'Nana Akosua Serwaa Owusu-Ansah Agyemang Prempeh';

        $this->assertSame([17, 21], $this->sizes($rows));
    }

    public function test_when_every_row_wraps_fewer_go_on_a_page(): void
    {
        $sizes = $this->sizes($this->rows(60, ['service' => 'Thanksgiving and Dedication Service']));

        $this->assertLessThan(17, $sizes[0]);
        $this->assertLessThan(21, $sizes[1]);
        $this->assertSame(60, array_sum($sizes));
    }

    public function test_every_row_is_drawn_once_numbered_in_order_with_one_table_per_page(): void
    {
        $html = $this->html($this->rows(62));

        $this->assertSame(4, substr_count($html, '<table class="data"'));
        $this->assertSame(3, substr_count($html, 'page-break-before: always;'));
        preg_match_all('/<tr>\s*<td>(\d+)<\/td>/', $html, $m);
        $this->assertSame(array_map('strval', range(1, 62)), $m[1]);
    }

    public function test_a_row_with_no_check_in_or_method_gives_its_status_the_width_of_all_three(): void
    {
        $html = $this->html($this->rows(1, ['status' => 'Missed after attending before', 'check_in' => '', 'method' => '']));
        $this->assertStringContainsString('<td colspan="3">Missed after attending before</td>', $html);

        $this->assertStringNotContainsString('<td colspan="3">', $this->html($this->rows(1)));
        $this->assertStringNotContainsString('<td colspan="3">', $this->html($this->rows(1, ['check_in' => '', 'method' => 'Manual'])));
    }
}
