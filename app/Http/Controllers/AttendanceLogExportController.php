<?php

namespace App\Http\Controllers;

use App\Exports\AttendanceLogExport;
use App\Services\Attendance\AttendanceLogList;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Downloads of the Attendance Logs records, with the page's filters. Read-only. */
class AttendanceLogExportController extends Controller
{
    public const EXCEL_MAX_ROWS = 20000;

    public const PDF_MAX_ROWS = 2000;

    public function excel(Request $request)
    {
        $list = AttendanceLogList::from($request->query());

        if ($refusal = $this->refuse($list, 'an Excel file', (int) config('attendance.log_export.excel_max_rows', self::EXCEL_MAX_ROWS))) {
            return $refusal;
        }

        $this->allowMemory();

        return (new AttendanceLogExport($list))->download();
    }

    public function pdf(Request $request)
    {
        $list = AttendanceLogList::from($request->query());

        if ($refusal = $this->refuse($list, 'a PDF', (int) config('attendance.log_export.pdf_max_rows', self::PDF_MAX_ROWS))) {
            return $refusal;
        }

        $this->allowMemory();
        set_time_limit(180);

        $pdf = Pdf::loadView('attendance.pdf.logs', [
            'columns'     => AttendanceLogList::COLUMNS,
            'rows'        => iterator_to_array($list->rows()),
            'description' => $list->description(),
            'churchName'  => config('app.name'),
            'generatedAt' => now()->format('M d, Y g:i A'),
        ])->setPaper('a4', 'landscape');

        return $pdf->download(AttendanceLogExport::filename($list, 'pdf'));
    }

    /** Back to the page, with the reason, when the filters are unusable or there are too many records. */
    private function refuse(AttendanceLogList $list, string $what, int $most): ?RedirectResponse
    {
        if ($list->error() !== null) {
            // As asked for, so the page finds the same problem and says what it is.
            return redirect()->route('attendance.index', request()->query());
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
