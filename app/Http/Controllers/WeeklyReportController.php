<?php

namespace App\Http\Controllers;

use App\Services\WeeklyReport\CashGroupMissing;
use App\Services\WeeklyReport\WeeklyAnalysis;
use App\Services\WeeklyReport\WeeklyBankBalances;
use App\Services\WeeklyReport\WeeklyCover;
use App\Services\WeeklyReport\WeeklyReport;
use App\Services\WeeklyReport\WeeklyReportPdf;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class WeeklyReportController extends Controller
{
    /** The report on screen: the entries to check first, then its pages in the PDF's order. */
    public function show(Request $request, WeeklyReport $weekly, WeeklyAnalysis $analysis, WeeklyBankBalances $bank, WeeklyCover $cover)
    {
        $chosen = $this->chosen($request);
        if ($chosen instanceof RedirectResponse) {
            return $chosen;
        }

        try {
            $report = $weekly->build($chosen['from'], $chosen['to']);
        } catch (CashGroupMissing $e) {
            $report = null;
            $problem = $e->getMessage();
        }

        $placed = $report ? $analysis->build($report) : null;

        return view('finance.weekly-report', $chosen + [
            'report'   => $report,
            'analysis' => $placed,
            'bank'     => $report ? $bank->build($report, $placed) : null,
            'coverNote' => $report ? $cover->build($report) : null,
            'periods'  => $this->periods(),
            'problem'  => $problem ?? null,
        ]);
    }

    /** The report as a PDF, for the same dates and title as the screen. */
    public function pdf(Request $request, WeeklyReport $weekly, WeeklyReportPdf $document)
    {
        $chosen = $this->chosen($request);
        if ($chosen instanceof RedirectResponse) {
            return $chosen;
        }
        ['from' => $from, 'to' => $to, 'title' => $title] = $chosen;
        $screen = redirect()->route('finance.weekly-report', compact('from', 'to', 'title'));

        try {
            $report = $weekly->build($from, $to);
        } catch (CashGroupMissing) {
            return $screen;   // the screen says what is wrong
        }

        // Tithe entries are not listed in the PDF, so they do not count.
        $entries = collect($report['receipts'])->merge($report['payments'])
            ->reject(fn (array $line) => $line['key'] === 'tithes')
            ->sum(fn (array $line) => count($line['rows']));
        $most = config('weekly_report.pdf_max_entries');
        if ($entries > $most) {
            return $screen->withErrors(['pdf' => 'These dates have ' . number_format($entries) . ' entries, too many for a PDF (at most '
                . number_format($most) . '). Choose a shorter period.']);
        }

        $this->allowMemory();

        return $document->make($report, $title)->download("Weekly-Report-{$from}-to-{$to}.pdf");
    }

    /**
     * The dates and title asked for (last week by default), or the way back to the plain
     * screen, which cannot fail, when they are not usable.
     *
     * @return array{from: string, to: string, title: string, autoTitle: string}|RedirectResponse
     */
    private function chosen(Request $request): array|RedirectResponse
    {
        $validator = Validator::make($request->query(), [
            'from'       => ['nullable', 'required_with:to', 'date_format:Y-m-d'],
            'to'         => ['nullable', 'required_with:from', 'date_format:Y-m-d', 'after_or_equal:from'],
            'title'      => ['nullable', 'string', 'max:150'],
            'auto_title' => ['nullable', 'string', 'max:150'],
        ], [], ['from' => 'From date', 'to' => 'To date']);

        if ($validator->fails()) {
            return redirect()->route('finance.weekly-report')->withErrors($validator)->withInput();
        }

        [$from, $to] = $request->filled('from')
            ? [$request->query('from'), $request->query('to')]
            : $this->periods()['Last week'];

        // A title left as it was suggested follows the dates; a typed one is kept.
        $autoTitle = $this->suggestedTitle($from, $to);
        $typed = trim((string) $request->query('title'));
        $title = $typed === '' || $typed === $request->query('auto_title') ? $autoTitle : $typed;

        return compact('from', 'to', 'title', 'autoTitle');
    }

    /** The shortcuts: label => [From, To]. */
    private function periods(): array
    {
        return ['Last week' => $this->lastWeeks(1), 'Last two weeks' => $this->lastWeeks(2)];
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

    /** A long report needs more than PHP's usual memory to lay out. Never lowers the limit. */
    private function allowMemory(): void
    {
        $limit = (string) ini_get('memory_limit');
        if ($limit !== '-1' && ini_parse_quantity($limit) < ini_parse_quantity('512M')) {
            ini_set('memory_limit', '512M');
        }
    }
}
