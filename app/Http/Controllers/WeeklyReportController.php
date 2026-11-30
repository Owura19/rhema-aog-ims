<?php

namespace App\Http\Controllers;

use App\Services\WeeklyReport\CashGroupMissing;
use App\Services\WeeklyReport\WeeklyReport;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class WeeklyReportController extends Controller
{
    /** Page 1 of the weekly report: receipts and payments, with the entries to check first. */
    public function show(Request $request, WeeklyReport $weekly)
    {
        $validator = Validator::make($request->query(), [
            'from'       => ['nullable', 'required_with:to', 'date_format:Y-m-d'],
            'to'         => ['nullable', 'required_with:from', 'date_format:Y-m-d', 'after_or_equal:from'],
            'title'      => ['nullable', 'string', 'max:150'],
            'auto_title' => ['nullable', 'string', 'max:150'],
        ], [], ['from' => 'From date', 'to' => 'To date']);

        // Back to the plain page (which cannot fail), keeping what was typed.
        if ($validator->fails()) {
            return redirect()->route('finance.weekly-report')->withErrors($validator)->withInput();
        }

        $periods = ['Last week' => $this->lastWeeks(1), 'Last two weeks' => $this->lastWeeks(2)];
        [$from, $to] = $request->filled('from')
            ? [$request->query('from'), $request->query('to')]
            : $periods['Last week'];

        // A title left as it was suggested follows the dates; a typed one is kept.
        $autoTitle = $this->suggestedTitle($from, $to);
        $typed = trim((string) $request->query('title'));
        $title = $typed === '' || $typed === $request->query('auto_title') ? $autoTitle : $typed;

        try {
            $report = $weekly->build($from, $to);
        } catch (CashGroupMissing $e) {
            $report = null;
            $problem = $e->getMessage();
        }

        return view('finance.weekly-report', compact('report', 'periods', 'from', 'to', 'title', 'autoTitle') + ['problem' => $problem ?? null]);
    }

    /** The last $weeks complete weeks, Monday to Sunday, before the current one. */
    private function lastWeeks(int $weeks): array
    {
        $sunday = CarbonImmutable::today()->startOfWeek(CarbonInterface::MONDAY)->subDay();

        return [$sunday->subWeeks($weeks)->addDay()->toDateString(), $sunday->toDateString()];
    }

    private function suggestedTitle(string $from, string $to): string
    {
        $start = CarbonImmutable::parse($from);
        $end = CarbonImmutable::parse($to);
        $days = (int) $start->diffInDays($end) + 1;
        $date = fn (CarbonImmutable $d) => $d->format('jS F, Y');

        return match (true) {
            $days <= 7   => "For the week ending {$date($end)}",
            $days === 14 => "For the two weeks ending {$date($end)}",
            default      => "For the period {$date($start)} to {$date($end)}",
        };
    }
}
