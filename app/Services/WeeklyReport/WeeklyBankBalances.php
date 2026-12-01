<?php

namespace App\Services\WeeklyReport;

use App\Services\OpeningBalances;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The "Bank Deposits & Balances" page: for each of the church's accounts, what it should
 * hold if every week's net is banked.
 *
 *  - Deposit: the account's net on the analysis page before any loan repayment paid from
 *    it, plus money transferred to it from another of these accounts. (Money moved in
 *    from cash is the banking of that net.)
 *  - Withdrawal: every transfer out of the account, and every loan repayment taken from
 *    it. Other payments are already in the net.
 *  - Bal b/f: the opening balance (as at the end of its date), plus Deposit less Withdrawal,
 *    worked the same way, for the days after that date and before the week. Older ledger
 *    entries are never added.
 *  - Balance: Bal b/f + Deposit - Withdrawal.
 *
 * With no opening balance saved at all, or a week starting on or before the opening date,
 * b/f and balance are unknown (null). Once any is saved, an account without one starts at
 * 0.00. Read-only; sums are worked in pesewas.
 */
class WeeklyBankBalances
{
    public function __construct(
        private readonly WeeklyReport $weekly,
        private readonly WeeklyAnalysis $analysis,
        private readonly OpeningBalances $openings,
    ) {}

    /**
     * @param  array  $report    as built by WeeklyReport
     * @param  array  $analysis  as built by WeeklyAnalysis from that report
     * @return array{
     *     rows: list<array{code: string, name: string, bf: ?float, deposit: float, withdrawal: float, balance: ?float, received: list<array{from: string, amount: float}>}>,
     *     totals: array{bf: ?float, deposit: float, withdrawal: float, balance: ?float},
     *     loan_withdrawals: bool,
     *     assumed_zero: list<string>
     * }
     */
    public function build(array $report, array $analysis): array
    {
        $names = config('weekly_report.bank_page.names');
        $codes = config('weekly_report.church_accounts');
        $week = $this->movements($report, $analysis);
        [$opening, $assumedZero] = $this->openings($codes);

        // What happened between each opening date and the week (normally one date for all).
        $between = [];
        foreach (array_unique(array_column(array_filter($opening), 'date')) as $date) {
            if ($report['from'] > $date) {
                $between[$date] = $this->since($date, $report['from']);
            }
        }

        $rows = [];
        foreach ($codes as $code) {
            $moved = $week[$code];
            $start = $opening[$code];
            $bf = null;
            if ($start && $report['from'] > $start['date']) {
                $earlier = $between[$start['date']][$code] ?? ['deposit' => 0, 'withdrawal' => 0];
                $bf = $start['pesewas'] + $earlier['deposit'] - $earlier['withdrawal'];
            }

            $rows[] = [
                'code'       => $code,
                'name'       => $names[$code],
                'bf'         => $bf,
                'deposit'    => $moved['deposit'],
                'withdrawal' => $moved['withdrawal'],
                'balance'    => $bf === null ? null : $bf + $moved['deposit'] - $moved['withdrawal'],
                'received'   => collect($moved['received'])->map(fn (int $amount, string $from) => ['from' => $names[$from], 'amount' => $this->cedis($amount)])->values()->all(),
            ];
        }

        // A total is only as complete as its parts.
        $total = function (string $column) use ($rows) {
            $values = array_column($rows, $column);

            return in_array(null, $values, true) ? null : $this->cedis(array_sum($values));
        };
        $totals = ['bf' => $total('bf'), 'deposit' => $total('deposit'), 'withdrawal' => $total('withdrawal'), 'balance' => $total('balance')];

        $rows = array_map(function (array $row) {
            foreach (['bf', 'deposit', 'withdrawal', 'balance'] as $column) {
                $row[$column] = $row[$column] === null ? null : $this->cedis($row[$column]);
            }

            return $row;
        }, $rows);

        // Listed only when the zero is actually used: not for a week showing no balances.
        $used = $report['from'] > (string) collect($opening)->filter()->max('date');

        return [
            'rows'             => $rows,
            'totals'           => $totals,
            'loan_withdrawals' => collect($week)->contains(fn (array $moved) => $moved['repaid'] > 0),   // in this week
            'assumed_zero'     => $used ? $assumedZero : [],
        ];
    }

    /**
     * Each account's saved opening balance. 1535 is part of the funeral account. When some
     * account has one, those without start at zero on the latest saved date.
     *
     * @return array{array<string, ?array{pesewas: int, date: string}>, list<string>} by code, and the names given zero
     */
    private function openings(array $codes): array
    {
        $saved = $this->openings->current();
        $ids = $this->openings->accounts()->pluck('id', 'code');

        $opening = [];
        foreach ($codes as $code) {
            $own = collect($this->accountsOf($code))->map(fn (string $c) => $saved[$ids[$c] ?? 0] ?? null)->filter();
            $opening[$code] = $own->isEmpty() ? null : ['pesewas' => $own->sum('pesewas'), 'date' => $own->max('date')];
        }

        $latest = collect($opening)->filter()->max('date');
        if ($latest === null) {
            return [$opening, []];
        }

        $assumed = [];
        foreach ($opening as $code => $own) {
            if (! $own) {
                $opening[$code] = ['pesewas' => 0, 'date' => $latest];
                $assumed[] = config('weekly_report.bank_page.names')[$code];
            }
        }

        return [$opening, $assumed];
    }

    /** Deposits and withdrawals after $date and before $from. */
    private function since(string $date, string $from): array
    {
        $first = CarbonImmutable::parse($date)->addDay()->toDateString();
        $last = CarbonImmutable::parse($from)->subDay()->toDateString();
        if ($first > $last) {
            return [];
        }

        $report = $this->weekly->build($first, $last);

        return $this->movements($report, $this->analysis->build($report), byWeek: true);
    }

    /**
     * Each account's deposit and withdrawal over a report's period, in pesewas.
     *
     * With $byWeek the tithe is split 80/20 week by week (Monday to Sunday), as each week's
     * own page did, so that what is brought forward equals the balances those pages showed.
     *
     * @return array<string, array{deposit: int, withdrawal: int, repaid: int, received: array<string, int>}>
     */
    private function movements(array $report, array $analysis, bool $byWeek = false): array
    {
        $nets = array_column($analysis['sections'], 'net', 'key');
        $moved = [];
        $pageCode = [];   // any account of a section => the code that stands for it here

        foreach (config('weekly_report.analysis.sections') as $section) {
            $code = $section['accounts'][0];
            foreach ($section['accounts'] as $account) {
                $pageCode[$account] = $code;
            }
            $moved[$code] = ['deposit' => $this->pesewas($nets[$section['key']]), 'withdrawal' => 0, 'repaid' => 0, 'received' => []];
        }

        // The analysis takes a loan repayment off the net of the account that paid it. Here it
        // is a withdrawal instead, so it goes back into the deposit.
        foreach ($this->loanRepayments($report) as $paid) {
            $code = $pageCode[$paid['account_code']] ?? null;
            if ($code === null) {
                continue;   // not paid from one of these accounts
            }
            $amount = $this->pesewas($paid['amount']);
            $moved[$code]['deposit'] += $amount;
            $moved[$code]['withdrawal'] += $amount;
            $moved[$code]['repaid'] += $amount;
        }

        if ($byWeek) {
            $tithe = config('weekly_report.analysis.tithe');
            $accounts = array_column(config('weekly_report.analysis.sections'), 'accounts', 'key');
            $extra = $this->weeklyTwenty($report) - $this->pesewas($report['tithe']['twenty']);
            $moved[$accounts[$tithe['remaining']][0]]['deposit'] -= $extra;
            $moved[$accounts[$tithe['tithe_on_tithe']][0]]['deposit'] += $extra;
        }

        foreach ($report['moves'] as $move) {
            $from = $pageCode[$move['from']] ?? null;
            $to = $pageCode[$move['to']] ?? null;
            if ($from === null || $from === $to) {
                continue;   // money from cash (banking), or within one account
            }
            $amount = $this->pesewas($move['amount']);
            $moved[$from]['withdrawal'] += $amount;
            if ($to !== null) {
                $moved[$to]['deposit'] += $amount;
                $moved[$to]['received'][$from] = ($moved[$to]['received'][$from] ?? 0) + $amount;
            }
        }

        return $moved;
    }

    /** @return list<array{account_code: ?string, amount: float}> what each loan repayment took from which account */
    private function loanRepayments(array $report): array
    {
        return collect($report['payments'])->flatMap(fn (array $line) => $line['rows'])
            ->where('source_type', 'loan_repayment')
            ->flatMap(fn (array $row) => $row['paid_from'])
            ->values()->all();
    }

    /** The 20% of the tithe, taken from each week's tithe total in turn, in pesewas. */
    private function weeklyTwenty(array $report): int
    {
        $rows = collect($report['receipts'])->firstWhere('key', 'tithes')['rows'] ?? [];

        return collect($rows)
            ->groupBy(fn (array $row) => CarbonImmutable::parse($row['date'])->startOfWeek(CarbonInterface::MONDAY)->toDateString())
            ->sum(fn ($week) => (int) round($week->sum(fn (array $row) => $this->pesewas($row['amount'])) * 0.2));
    }

    /** The ledger accounts that make up one account of the page. */
    private function accountsOf(string $code): array
    {
        return collect(config('weekly_report.analysis.sections'))->first(fn (array $s) => $s['accounts'][0] === $code)['accounts'] ?? [$code];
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
