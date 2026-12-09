<?php

namespace App\Services\WeeklyReport;

use Carbon\CarbonImmutable;

/**
 * The analysis page: the report's own receipts and payments, placed by what they are into the
 * sections of the workbook's analysis sheet (see config/weekly_report.php). It reads nothing
 * itself, so it works from exactly the figures of pages 1 to 3. Money that no section takes
 * is listed under "Other accounts". Sums are worked in pesewas.
 */
class WeeklyAnalysis
{
    /**
     * @param  array  $report  as built by WeeklyReport
     * @return array{
     *     heading: string, sections: list<array>, other: ?array,
     *     gross: float, paid: list<array{label: string, amount: float}>, expenditure: float, net: float,
     *     transfers: list<array>, differences: list<array{what: string, analysis: float, page_one: float}>
     * }
     */
    public function build(array $report): array
    {
        $config = config('weekly_report.analysis');

        $tithes = collect($report['receipts'])->firstWhere('key', 'tithes');
        // Receipt rows still to be placed; the tithe line is placed by its split.
        $receipts = collect($report['receipts'])->reject(fn (array $l) => $l['key'] === 'tithes')->flatMap(fn (array $l) => $l['rows'])->all();
        [$paid, $unplaced] = $this->placePayments($report['payments'], $config['sections']);

        $sections = [];
        $taken = [];   // indexes of the receipt rows some line has taken
        $gross = 0;
        $expenditure = 0;

        foreach ($config['sections'] as $section) {
            $lines = [];
            $income = 0;
            foreach ($section['lines'] as $line) {
                $rows = array_filter($receipts, fn (array $row) => $this->matches($row, $line['codes'] ?? [], $line['names'] ?? []));
                $taken += array_fill_keys(array_keys($rows), true);
                $income += $this->sum($rows);

                if ($line['by_day'] ?? false) {
                    foreach (collect($rows)->groupBy('date')->sortKeys() as $date => $of) {
                        $lines[] = ['label' => $line['label'] . ' - ' . strtoupper(CarbonImmutable::parse($date)->format('l j M')), 'amount' => $this->cedis($this->sum($of->all()))];
                    }
                } elseif ($rows || ($line['always'] ?? false)) {
                    $lines[] = ['label' => $line['label'], 'amount' => $this->cedis($this->sum($rows))];
                }
            }

            $tithe = null;
            if ($section['key'] === $config['tithe']['remaining']) {
                $tithe = $report['tithe'];
                $income += $this->pesewas($tithe['eighty']);
            }
            if ($section['key'] === $config['tithe']['tithe_on_tithe']) {
                $lines[] = ['label' => '20% TITHE ON TITHE', 'amount' => $report['tithe']['twenty']];
                $income += $this->pesewas($report['tithe']['twenty']);
            }

            $spent = $paid[$section['key']] ?? 0;
            $gross += $income;
            $expenditure += $spent;

            $sections[] = [
                'key'         => $section['key'],
                'heading'     => $section['heading'],
                'paid_label'  => $section['paid_label'],
                'tithe'       => $tithe,
                'lines'       => $lines,
                // What the offerings under the tithe came to (A/C 51).
                'offerings'   => $tithe ? $this->cedis($income - $this->pesewas($tithe['eighty'])) : null,
                'gross'       => $this->cedis($income),
                'expenditure' => $this->cedis($spent),
                'net'         => $this->cedis($income - $spent),
            ];
        }

        $other = $this->other(array_diff_key($receipts, $taken), $unplaced);
        $gross += $this->pesewas($other['gross'] ?? 0);
        $expenditure += $this->pesewas($other['expenditure'] ?? 0);

        $spending = collect($sections)->filter(fn (array $s) => $s['expenditure'] != 0)
            ->map(fn (array $s) => ['label' => $s['paid_label'], 'amount' => $s['expenditure']])->values();
        if ($other && $other['expenditure'] != 0) {
            $spending->push(['label' => 'Other accounts', 'amount' => $other['expenditure']]);
        }

        return [
            'heading'     => strtoupper(CarbonImmutable::parse($report['to'])->format('F Y')) . ' ANALYSIS',
            'sections'    => $sections,
            'other'       => $other,
            'gross'       => $this->cedis($gross),
            'paid'        => $spending->all(),
            'expenditure' => $this->cedis($expenditure),
            'net'         => $this->cedis($gross - $expenditure),
            'transfers'   => $report['transfers'],
            'differences' => $this->differences($report, $gross, $expenditure),
        ];
    }

    /**
     * @return array{array<string, int>, list<array>} section key => pesewas paid, and the
     *     payments (with the pesewas) that belong to no section
     */
    private function placePayments(array $lines, array $sections): array
    {
        $paid = [];
        $unplaced = [];

        foreach ($lines as $line) {
            foreach ($line['rows'] as $row) {
                if (! ($row['counted'] ?? true)) {
                    continue;   // listed on its note, but not in any total
                }
                $listed = collect($sections)->first(fn (array $s) => $this->matches($row, $s['expense_codes'] ?? [], $s['expense_names'] ?? []));

                foreach ($row['paid_from'] as $portion) {
                    $own = collect($sections)->first(fn (array $s) => in_array($portion['account_code'], $s['accounts'], true));
                    $section = $own ?? $listed;
                    if ($section) {
                        $paid[$section['key']] = ($paid[$section['key']] ?? 0) + $this->pesewas($portion['amount']);
                    } else {
                        $unplaced[] = ['amount' => $portion['amount']] + $row;
                    }
                }
            }
        }

        return [$paid, $unplaced];
    }

    /** The section for money nothing else takes, by account; null when there is none. */
    private function other(array $receipts, array $payments): ?array
    {
        if (! $receipts && ! $payments) {
            return null;
        }
        $byAccount = fn (array $rows) => collect($rows)->groupBy('account_code')->sortKeys()
            ->map(fn ($of) => ['label' => $of[0]['account_name'], 'amount' => $this->cedis($this->sum($of->all()))])->values()->all();
        $in = $this->sum($receipts);
        $out = $this->sum($payments);

        return [
            'lines'       => $byAccount($receipts),
            'payments'    => $byAccount($payments),
            'gross'       => $this->cedis($in),
            'expenditure' => $this->cedis($out),
            'net'         => $this->cedis($in - $out),
        ];
    }

    /** Where the analysis does not agree with page 1. Empty when it reconciles. */
    private function differences(array $report, int $gross, int $expenditure): array
    {
        return collect([
            ['GROSS INCOME / TOTAL RECEIPTS', $gross, $this->pesewas($report['total_receipts'])],
            ['EXPENDITURES / TOTAL PAYMENTS', $expenditure, $this->pesewas($report['total_payments'])],
            ['NET INCOME / CASH & CASH EQUIVALENT', $gross - $expenditure, $this->pesewas($report['balance'])],
        ])
            ->reject(fn (array $d) => $d[1] === $d[2])
            ->map(fn (array $d) => ['what' => $d[0], 'analysis' => $this->cedis($d[1]), 'page_one' => $this->cedis($d[2])])
            ->values()->all();
    }

    private function matches(array $row, array $codes, array $names): bool
    {
        return in_array($row['account_code'], $codes, true) || in_array($row['account_name'], $names, true);
    }

    private function sum(array $rows): int
    {
        return array_sum(array_map(fn (array $row) => $this->pesewas($row['amount']), $rows));
    }

    private function pesewas(float|int $amount): int
    {
        return (int) round($amount * 100);
    }

    private function cedis(int $pesewas): float
    {
        return (float) ($pesewas / 100);
    }
}
