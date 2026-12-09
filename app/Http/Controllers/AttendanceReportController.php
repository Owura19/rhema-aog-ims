<?php

namespace App\Http\Controllers;

use App\Exports\AttendanceFollowUpExport;
use App\Exports\AttendanceMemberRecordExport;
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

    public function members(Request $request)
    {
        [$status, $q] = $this->memberFilters($request);
        $record = $this->reports->memberRecord();

        return view('attendance.reports.members', [
            'tracked' => $record['tracked'], 'status' => $status, 'q' => $q, 'statuses' => AttendanceReports::STATUSES,
            'counts' => collect($record['rows'])->countBy('status')->all(),
            'rows' => $this->filterMembers($record['rows'], $status, $q),
        ]);
    }

    /** The member record as .xlsx: the same rows, with the same filters, as the page. */
    public function membersExport(Request $request): StreamedResponse
    {
        [$status, $q] = $this->memberFilters($request);
        $record = $this->reports->memberRecord();
        $export = new AttendanceMemberRecordExport($this->filterMembers($record['rows'], $status, $q), $record['latest']);

        return response()->streamDownload(fn () => $export->write(), $export->filename(), [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /** @return array{0: string, 1: string} the status filter (one of the statuses, or '') and the search text */
    private function memberFilters(Request $request): array
    {
        $status = (string) $request->query('status');

        return [in_array($status, AttendanceReports::STATUSES, true) ? $status : '', trim((string) $request->query('q'))];
    }

    private function filterMembers(array $rows, string $status, string $q): array
    {
        return array_values(array_filter($rows, fn (array $row) => ($status === '' || $row['status'] === $status)
            && ($q === '' || mb_stripos($row['name'], $q) !== false || mb_stripos($row['member_id'], $q) !== false)));
    }

    /** The number of Sundays asked for, if it is one of the offered numbers; otherwise the first offered. */
    private function weeks(Request $request): int
    {
        $choices = config('attendance.weeks');
        $asked = (int) $request->query('weeks');

        return in_array($asked, $choices, true) ? $asked : $choices[0];
    }
}
