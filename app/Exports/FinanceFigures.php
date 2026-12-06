<?php

namespace App\Exports;

use App\Models\Account;
use App\Models\Transaction;
use Illuminate\Support\Collection;

/**
 * The figures of the Excel finance export for one year: each income and expenditure row, built
 * from the account every confirmed transaction is posted to (rows: config weekly_report.excel).
 * Money that no row takes is kept on an "Unclassified" row, so the rows always add up to the
 * total, which is every confirmed transaction of that category. Read-only; sums are in pesewas.
 */
class FinanceFigures
{
    public function __construct(private readonly int $year) {}

    /**
     * @return array{income: array, expense: array} each block:
     *     rows: list<row>, unclassified: row, months: array<int, int>, total: int
     *   and a row: ref, label, months (1..12 => pesewas), total, accounts: list<{code, name, months, total}>
     */
    public function build(): array
    {
        $accounts = Account::orderBy('code')->get()->keyBy('id');
        $money = $this->money();

        return [
            'income'  => $this->block('Income', config('weekly_report.excel.income'), $accounts, $money['Income'] ?? []),
            'expense' => $this->block('Expense', config('weekly_report.excel.expense'), $accounts, $money['Expense'] ?? []),
        ];
    }

    /** @return array<string, array<int, array<int, int>>> category => account id (0: none) => month => pesewas */
    private function money(): array
    {
        $money = [];
        $rows = Transaction::query()
            ->where('status', 'Confirmed')
            ->whereYear('transaction_date', $this->year)
            ->selectRaw('category, COALESCE(account_id, 0) AS account, MONTH(transaction_date) AS month, SUM(amount) AS total')
            ->groupBy('category', 'account', 'month')
            ->get();

        foreach ($rows as $row) {
            $money[$row->category][(int) $row->account][(int) $row->month] = (int) round((float) $row->total * 100);
        }

        return $money;
    }

    private function block(string $category, array $definitions, Collection $accounts, array $money): array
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
        foreach ($owner as $id => $i) {
            $account = $accounts[$id];
            if (! $account->is_group || isset($money[$id])) {
                $rows[$i]['accounts'][] = $this->line($account->code, $account->name, $money[$id] ?? []);
            }
        }

        $months = $this->emptyMonths();
        foreach ($money as $id => $byMonth) {
            $i = $owner[$id] ?? null;
            foreach ($byMonth as $month => $pesewas) {
                $months[$month] += $pesewas;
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

        foreach ($rows as &$row) {
            usort($row['accounts'], fn (array $a, array $b) => strcmp($a['code'], $b['code']));
        }
        unset($row);
        usort($unclassified['accounts'], fn (array $a, array $b) => strcmp($a['code'], $b['code']));

        return ['rows' => $rows, 'unclassified' => $unclassified, 'months' => $months, 'total' => array_sum($months)];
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
