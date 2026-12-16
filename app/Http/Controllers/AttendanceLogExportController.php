<?php

namespace App\Http\Controllers;

use App\Exports\AttendanceLogExport;
use App\Services\Attendance\AttendanceLogList;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Downloads of the Attendance Logs records, with the page's filters. Read-only. */
class AttendanceLogExportController extends Controller
{
    public const EXCEL_MAX_ROWS = 20000;

    public function excel(Request $request)
    {
        $list = AttendanceLogList::from($request->query());

        if ($refusal = $this->refuse($list, 'an Excel file', (int) config('attendance.log_export.excel_max_rows', self::EXCEL_MAX_ROWS))) {
            return $refusal;
        }

        $this->allowMemory();

        return (new AttendanceLogExport($list))->download();
    }

    /** Back to the page, with the reason, when the dates are unusable or there are too many records. */
    private function refuse(AttendanceLogList $list, string $what, int $most): ?RedirectResponse
    {
        if ($list->error() !== null) {
            return redirect()->route('attendance.index', $list->filters() + request()->only(['from', 'to']));
        }

        $count = $list->query()->count();
        if ($count <= $most) {
            return null;
        }

        return redirect()->route('attendance.index', $list->filters())->withErrors(['export' => 'These are '
            . number_format($count) . " records, too many for {$what} (at most " . number_format($most)
            . '). Choose a service or a date range, click Filter, and export again.']);
    }

    private function allowMemory(): void
    {
        $limit = (string) ini_get('memory_limit');
        if ($limit !== '-1' && ini_parse_quantity($limit) < ini_parse_quantity('512M')) {
            ini_set('memory_limit', '512M');
        }
    }
}
