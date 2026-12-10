<?php

namespace App\Exports;

use App\Models\Account;
use App\Models\FinanceHistoryLine;
use App\Models\Transaction;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * The figures of the monthly Income & Expenditure statement (the Excel finance export and its screen)
 * for one year: each income and expenditure row, with a column per month.
 *
 * Where each month comes from:
 *   - live months: every confirmed transaction of the month, by the account it is posted to
 *     (rows: config weekly_report.excel);
 *   - history months (Jan to Jun 2026): only what was imported into finance_history_lines. The ledger
 *     holds nothing for them, so a month that was never imported is "No records";
 *   - "No records" months (July 2026) have no figures anywhere and are shown as such, never as zeros.
 *
 * Harvest Proceeds and Project Offering also appear on the expenditure side (B4, B5): each month
 * they simply repeat the income line (a reporting line; nothing is read from payments, and the loan
 * and its repayments are never touched). Money that no row takes is kept on an "Unclassified" row, so
 * the rows always add up to the total. Read-only; sums are in pesewas.
 */
class FinanceFigures
{
    public function __construct(private readonly int $year) {}

    /**
     * @return array{income: array, expense: array, sources: array<int, string>, no_records: list<int>, footnotes: list<array>}
     *   each block: rows: list<row>, unclassified: row, months: array<int, int>, total: int
     *   a row: ref, label, months (1..12 => pesewas), total, accounts: list<{code, name, months, total}>
     *   sources: month => 'live' | 'history' | 'none' ('none' is "No records")
     */
    public function build(): array
    {
        $accounts = Account::orderBy('code')->get()->keyBy('id');
        $history = $this->history();
        $sources = $this->sources($history['months']);
        $skip = array_keys(array_filter($sources, fn (string $source) => $source !== 'live'));
        $money = $this->money($skip);

        $income = $this->block('Income', config('weekly_report.excel.income'), $accounts, $money['Income'] ?? [], $history['lines']['income'] ?? []);
        $expense = $this->block('Expense', config('weekly_report.excel.expense'), $accounts, $money['Expense'] ?? [], $history['lines']['expense'] ?? [], $income['rows']);

        return [
            'income'     => $income,
            'expense'    => $expense,
            'sources'    => $sources,
            'no_records' => array_keys(array_filter($sources, fn (string $source) => $source === 'none')),
            'footnotes'  => $this->footnotes(),
        ];
    }

    /** @return array<int, string> month => 'live' | 'history' | 'none' */
    private function sources(array $monthsWithHistory): array
    {
        $config = config('weekly_report.excel.history');
        $applies = is_array($config) && (int) ($config['year'] ?? 0) === $this->year;
        $sources = [];

        foreach (range(1, 12) as $month) {
            $sources[$month] = 'live';
            if ($applies && in_array($month, $config['months'] ?? [], true)) {
                $sources[$month] = in_array($month, $monthsWithHistory, true) ? 'history' : 'none';
            }
            if ($applies && in_array($month, $config['no_records'] ?? [], true)) {
                $sources[$month] = 'none';
            }
        }

        return $sources;
    }

    /**
     * The active history for the year: line-level rows and sub-lines, in pesewas.
     *
     * @return array{months: list<int>, lines: array<string, array<string, array{line: array<int, int>, subs: array<string, array<int, int>>}>>}
     */
    private function history(): array
    {
        $config = config('weekly_report.excel.history');
        $empty = ['months' => [], 'lines' => []];
        if (! is_array($config) || (int) ($config['year'] ?? 0) !== $this->year || ! Schema::hasTable('finance_history_lines')) {
            return $empty;
        }

        $lines = [];
        $months = [];
        $rows = FinanceHistoryLine::query()
            ->whereHas('import', fn ($q) => $q->where('status', 'active'))
            ->where('year', $this->year)
            ->whereIn('month', $config['months'] ?? [])
            ->orderBy('id')->get();

        foreach ($rows as $row) {
            $months[$row->month] = $row->month;
            if ($row->sub_line === '') {
                $lines[$row->section][$row->ref]['line'][$row->month] = ($lines[$row->section][$row->ref]['line'][$row->month] ?? 0) + $row->amount_pesewas;
            } else {
                $lines[$row->section][$row->ref]['subs'][$row->sub_line][$row->month] = ($lines[$row->section][$row->ref]['subs'][$row->sub_line][$row->month] ?? 0) + $row->amount_pesewas;
            }
        }

        return ['months' => array_values($months), 'lines' => $lines];
    }

    /**
     * Live money: category => account id (0: none) => month => pesewas, leaving out the months
     * that come from history or have no records.
     *
     * @param  list<int>  $skipMonths
     * @return array<string, array<int, array<int, int>>>
     */
    private function money(array $skipMonths): array
    {
        $money = [];
        $rows = Transaction::query()
            ->where('status', 'Confirmed')
            ->whereYear('transaction_date', $this->year)
            ->when($skipMonths, fn ($q) => $q->whereRaw('MONTH(transaction_date) NOT IN (' . implode(',', array_map('intval', $skipMonths)) . ')'))
            ->selectRaw('category, COALESCE(account_id, 0) AS account, MONTH(transaction_date) AS month, SUM(amount) AS total')
            ->groupBy('category', 'account', 'month')
            ->get();

        foreach ($rows as $row) {
            $money[$row->category][(int) $row->account][(int) $row->month] = (int) round((float) $row->total * 100);
        }

        return $money;
    }

    /**
     * Confirmed payments of the year that the Weekly Report lists but does not count (the PV-00253 rule).
     * They ARE counted here, because they were paid; this lists them so the statement can say so.
     *
     * @return list<array{reference: ?string, date: string, amount: int, account: string, description: ?string}>
     */
    private function footnotes(): array
    {
        return Transaction::query()
            ->with('account')
            ->where('status', 'Confirmed')->where('weekly_report_excluded', true)
            ->whereYear('transaction_date', $this->year)
            ->orderBy('transaction_date')->orderBy('id')->get()
            ->map(fn (Transaction $t) => [
                'reference'   => $t->reference,
                'date'        => $t->transaction_date->toDateString(),
                'amount'      => (int) round((float) $t->amount * 100),
                'account'     => $t->account ? "{$t->account->code} {$t->account->name}" : '(no account)',
                'description' => $t->description,
            ])->all();
    }

    /**
     * @param  array<string, array{line?: array<int, int>, subs?: array<string, array<int, int>>}>  $history  by row ref
     * @param  list<array>|null  $incomeRows  the income rows, which the mirror rows repeat
     */
    private function block(string $category, array $definitions, Collection $accounts, array $money, array $history, ?array $incomeRows = null): array
    {
        $rows = array_map(fn (array $d) => $this->row($d) + ['accounts' => []], $definitions);
        $unclassified = ['ref' => '', 'label' => 'Unclassified', 'months' => $this->emptyMonths(), 'total' => 0, 'accounts' => []];
        $owner = [];   // account id => index of the row that takes it

        foreach ($accounts->where('type', $category) as $account) {
            foreach ($rows as $i => $row) {
                if ($this->takes($row, $account, $accounts)) {
                    $owner[$account->id] = $i;
                    break;
                }
            }
        }

        // Every account of a row is listed, with its money; a group only when it has some.
        $noteNames = config('weekly_report.excel.note_names', []);
        foreach ($owner as $id => $i) {
            $account = $accounts[$id];
            if (! $account->is_group || isset($money[$id])) {
                $rows[$i]['accounts'][] = $this->line($account->code, $noteNames[$account->code] ?? $account->name, $money[$id] ?? []);
            }
        }

        foreach ($money as $id => $byMonth) {
            $i = $owner[$id] ?? null;
            foreach ($byMonth as $month => $pesewas) {
                if ($i === null) {
                    $unclassified['months'][$month] += $pesewas;
                } else {
                    $rows[$i]['months'][$month] += $pesewas;
                }
            }
            if ($i === null) {
                $account = $accounts->get($id);
                $unclassified['total'] += array_sum($byMonth);
                $unclassified['accounts'][] = $this->line($account?->code ?? '', $account?->name ?? '(no account)', $byMonth)
                    + ['kind' => $account ? "{$account->type} account" : 'no account'];
            } else {
                $rows[$i]['total'] += array_sum($byMonth);
            }
        }

        foreach ($rows as $i => $row) {
            if (isset($row['mirror'])) {
                $rows[$i] = $this->mirrored($row, collect($incomeRows)->firstWhere('ref', $row['mirror']));
            } elseif (isset($history[$row['ref']])) {
                $rows[$i] = $this->withHistory($row, $history[$row['ref']]);
            }
        }

        $months = $unclassified['months'];
        foreach ($rows as &$row) {
            foreach ($row['months'] as $month => $pesewas) {
                $months[$month] += $pesewas;
            }
            usort($row['accounts'], fn (array $a, array $b) => strcmp($a['code'], $b['code']));
        }
        unset($row);
        usort($unclassified['accounts'], fn (array $a, array $b) => strcmp($a['code'], $b['code']));

        return ['rows' => $rows, 'unclassified' => $unclassified, 'months' => $months, 'total' => array_sum($months)];
    }

    /** A row with its imported months added: the line itself, then each sub-line (sharing a line with a live account of the same name). */
    private function withHistory(array $row, array $history): array
    {
        $subTotals = $this->emptyMonths();
        $byName = [];
        foreach ($row['accounts'] as $i => $account) {
            $byName[mb_strtolower($account['name'])] = $i;
        }

        foreach ($history['subs'] ?? [] as $name => $byMonth) {
            $key = mb_strtolower($name);
            $line = $this->line('', $name, $byMonth);
            foreach ($byMonth as $month => $pesewas) {
                $subTotals[$month] += $pesewas;
            }

            if (isset($byName[$key])) {
                $existing = $row['accounts'][$byName[$key]];
                foreach ($line['months'] as $month => $pesewas) {
                    $existing['months'][$month] += $pesewas;
                }
                $existing['total'] += $line['total'];
                $row['accounts'][$byName[$key]] = $existing;
            } else {
                $byName[$key] = count($row['accounts']);
                $row['accounts'][] = $line;
            }
        }

        $lineMonths = $this->emptyMonths();
        foreach ($history['line'] ?? [] as $month => $pesewas) {
            $lineMonths[$month] = $pesewas;
            $row['months'][$month] += $pesewas;
            $row['total'] += $pesewas;
        }

        // A line given with no sub-lines is shown whole as "Not itemised" (the import makes sub-lines add up exactly
        // to their line, so nothing else is ever left over), so a note always adds up to its row.
        $rest = $this->emptyMonths();
        foreach ($lineMonths as $month => $pesewas) {
            $rest[$month] = $pesewas - $subTotals[$month];
        }
        if (array_filter($rest)) {
            $row['accounts'][] = $this->line('', 'Not itemised', $rest);
        }

        return $row;
    }

    /** A mirror row: the income row's figures, month by month. */
    private function mirrored(array $row, ?array $source): array
    {
        if ($source === null) {
            return $row;
        }

        $row['months'] = $source['months'];
        $row['total'] = $source['total'];
        $row['accounts'] = $source['total'] === 0 ? [] : [$this->line('', "Same as {$source['ref']} {$source['label']}", $source['months'])];

        return $row;
    }

    /** A row's definition with the accounts of a borrowed weekly line added. */
    private function row(array $definition): array
    {
        $line = collect(config('weekly_report.receipts'))->firstWhere('key', $definition['line'] ?? null);

        return [
            'ref'    => $definition['ref'],
            'label'  => $definition['label'],
            'codes'  => array_merge($definition['codes'] ?? [], $line['codes'] ?? []),
            'names'  => $line['names'] ?? [],
            'mirror' => $definition['mirror'] ?? null,
            'months' => $this->emptyMonths(),
            'total'  => 0,
        ];
    }

    /** Whether the row lists the account, its group, or (an income account) its name. */
    private function takes(array $row, Account $account, Collection $accounts): bool
    {
        if ($account->type === 'Income' && in_array($account->name, $row['names'], true)) {
            return true;
        }

        for ($node = $account, $depth = 0; $node && $depth < 6; $node = $accounts->get($node->parent_id), $depth++) {
            if (in_array($node->code, $row['codes'], true)) {
                return true;
            }
        }

        return false;
    }

    private function line(string $code, string $name, array $byMonth): array
    {
        $months = $this->emptyMonths();
        foreach ($byMonth as $month => $pesewas) {
            $months[$month] = $pesewas;
        }

        return ['code' => $code, 'name' => $name, 'months' => $months, 'total' => array_sum($months)];
    }

    /** @return array<int, int> */
    private function emptyMonths(): array
    {
        return array_fill(1, 12, 0);
    }
}
