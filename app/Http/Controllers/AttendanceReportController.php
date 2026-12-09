<?php

namespace App\Http\Controllers;

use App\Services\Attendance\AttendanceReports;
use Illuminate\Http\Request;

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

    /** The number of Sundays asked for, if it is one of the offered numbers; otherwise the first offered. */
    private function weeks(Request $request): int
    {
        $choices = config('attendance.weeks');
        $asked = (int) $request->query('weeks');

        return in_array($asked, $choices, true) ? $asked : $choices[0];
    }
}
