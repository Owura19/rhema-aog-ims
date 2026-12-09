<?php

namespace App\Http\Controllers;

use App\Exports\AttendanceFollowUpExport;
use App\Services\Attendance\AttendanceReports;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The tabs of "Att. Reports" besides the original last-12-services view. Rules: AttendanceReports. */
class AttendanceReportController extends Controller
{
    public function __construct(private readonly AttendanceReports $reports) {}

    public function weekly(Request $request)
    {
        $weeks = $this->weeks($request);

        return view('attendance.reports.weekly', $this->reports->weekly($weeks) + ['weeks' => $weeks, 'choices' => config('attendance.weeks')]);
    }

    public function trend(Request $request)
    {
        $weeks = $this->weeks($request);

        return view('attendance.reports.trend', ['rows' => $this->reports->trend($weeks), 'weeks' => $weeks, 'choices' => config('attendance.weeks')]);
    }

    /** Who attended before and missed the latest Sunday; 'view attendance follow-up' only (phone numbers). */
    public function absentees(Request $request)
    {
        $list = $this->reports->absentees();
        $view = $request->query('view') === 'streak' ? 'streak' : 'latest';

        return view('attendance.reports.absentees', [
            'sunday' => $list['sunday'], 'tracked' => $list['tracked'], 'needs' => $list['needs'],
            'all' => $list['rows'], 'streak' => $list['two_or_more'], 'view' => $view,
            'rows' => $view === 'streak' ? $list['two_or_more'] : $list['rows'],
        ]);
    }

    public function absenteesExport(): StreamedResponse
    {
        $export = new AttendanceFollowUpExport($this->reports->absentees());

        return response()->streamDownload(fn () => $export->write(), $export->filename(), [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /** The number of Sundays asked for, if it is one of the offered numbers; otherwise the first offered. */
    private function weeks(Request $request): int
    {
        $choices = config('attendance.weeks');
        $asked = (int) $request->query('weeks');

        return in_array($asked, $choices, true) ? $asked : $choices[0];
    }
}
