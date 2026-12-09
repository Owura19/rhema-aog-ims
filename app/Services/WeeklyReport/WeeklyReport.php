<?php

namespace App\Services\WeeklyReport;

use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\LoanRepayment;
use App\Models\PaymentVoucher;
use App\Models\Transaction;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * The figures of the weekly financial report, read from the ledger. Read-only.
 *
 * A receipt is money entering a cash or bank account from outside; a payment is money
 * leaving one. In a journal entry that touches a cash or bank account, every other line
 * is therefore a receipt (credited) or a payment (debited), counted on that line's
 * account. Moves between the church's own accounts have no other line, so they are
 * neither; opening balances are left out. Dates are ledger entry dates, both ends
 * included. Sums are worked in pesewas so they add up exactly.
 */
class WeeklyReport
{
    /**
     * @return array{
     *     from: string, to: string,
     *     receipts: list<array{note: string, key: ?string, label: string, amount: float, breakdown: list<array>, rows: list<array>}>,
     *     payments: list<array{note: string, key: ?string, label: string, amount: float, breakdown: list<array>, rows: list<array>}>,
     *     total_receipts: float, total_payments: float, balance: float,
     *     transfers: list<array{date: string, from: string, to: string, amount: float, description: ?string}>,
     *     moves: list<array{date: string, from: string, to: string, amount: float}>,
     *     tithe: array{total: float, eighty: float, twenty: float},
     *     checks: array{no_ledger_entry: list<array>, income_on_expense_account: list<array>, payments_on_income_account: list<array>, outside_accounts: list<array>}
     * }
     */
    public function build(DateTimeInterface|string $from, DateTimeInterface|string $to): array
    {
        $from = CarbonImmutable::parse($from)->toDateString();
        $to = CarbonImmutable::parse($to)->toDateString();
        if ($from > $to) {
            throw new InvalidArgumentException("The From date ({$from}) is after the To date ({$to}).");
        }

        $accounts = Account::all()->keyBy('id');
        $cash = $this->cashAccountIds($accounts);
        $openingEquity = $accounts->whereIn('code', config('weekly_report.opening_equity_codes'))->keyBy('id');

        $entries = JournalEntry::with('lines')
            ->whereDate('entry_date', '>=', $from)
            ->whereDate('entry_date', '<=', $to)
            ->where(fn ($q) => $q->whereNull('source_type')->orWhere('source_type', '!=', 'opening_balance'))
            ->orderBy('entry_date')->orderBy('id')
            ->get();

        [$entries, $transactions] = $this->counted($entries);

        $vouchers = PaymentVoucher::whereIn('transaction_id', $transactions->keys())
            ->get(['transaction_id', 'voucher_no', 'paper_voucher_no'])->keyBy('transaction_id');

        $moved = ['receipts' => [], 'payments' => []];   // side => account id => detail rows
        $outside = [];                                    // account id => entry id => money in/out, in pesewas
        $transfers = [];
        $moves = [];
        $expected = array_merge(config('weekly_report.church_accounts'), config('weekly_report.unchecked_cash_accounts'));

        foreach ($entries as $entry) {
            [$cashLines, $otherLines] = $entry->lines->partition(fn ($l) => isset($cash[$l->account_id]));
            if ($cashLines->isEmpty() || $otherLines->contains(fn ($l) => $openingEquity->has($l->account_id))) {
                continue;
            }

            foreach ($cashLines as $line) {
                $account = $accounts[$line->account_id];
                if (! in_array($account->code, $expected, true)) {
                    $outside[$account->id][$entry->id] ??= ['entry' => $entry, 'in' => 0, 'out' => 0];
                    $outside[$account->id][$entry->id]['in'] += $this->pesewas($line->debit);
                    $outside[$account->id][$entry->id]['out'] += $this->pesewas($line->credit);
                }
            }

            if ($transfer = $this->transfer($entry, $cashLines, $accounts)) {
                $transfers[] = $transfer;
            }

            array_push($moves, ...$this->moves($entry, $cashLines, $otherLines, $accounts));

            if ($entry->source_type === 'bank_transfer') {
                continue;
            }

            $tx = $transactions->get($this->transactionId($entry));
            $payers = $this->payingAccounts($cashLines, $accounts);

            foreach ($otherLines as $line) {
                $net = $this->pesewas($line->credit) - $this->pesewas($line->debit);
                if ($net === 0) {
                    continue;
                }
                $account = $accounts[$line->account_id];

                $moved[$net > 0 ? 'receipts' : 'payments'][$account->id][] = [
                    'date'             => $entry->entry_date->toDateString(),
                    'reference'        => $tx?->reference ?? $entry->reference,
                    'description'      => $tx?->description ?: $entry->description,
                    'source_type'      => $entry->source_type,
                    'voucher_no'       => $tx ? $vouchers->get($tx->id)?->voucher_no : null,
                    'paper_voucher_no' => $tx ? $vouchers->get($tx->id)?->paper_voucher_no : null,
                    'giver'            => $tx?->member?->full_name ?: $tx?->payer_name,
                    'amount'           => $this->cedis(abs($net)),
                    'account_code'     => $account->code,
                    'account_name'     => $account->name,
                    'transaction_id'   => $tx?->id,
                    'journal_entry_id' => $entry->id,
                    'paid_from'        => $net < 0 ? $this->take($payers, -$net) : [],
                    // A payment Finance has marked to be left out of the totals is still listed, not counted
                    'counted'          => ! ($net < 0 && $entry->source_type === 'transaction' && $tx?->weekly_report_excluded),
                ];
            }
        }

        $receipts = $this->lines('receipts', 'Income', $moved['receipts'], $accounts);
        $payments = $this->lines('payments', 'Expense', $moved['payments'], $accounts);

        // Notes are numbered through the page in the order the lines are printed.
        $receipts = $this->numbered($receipts, 1);
        $payments = $this->numbered($payments, count($receipts) + 1);

        $totalIn = $this->total($receipts);
        $totalOut = $this->total($payments);

        $tithe = $this->pesewas(collect($receipts)->firstWhere('key', 'tithes')['amount'] ?? 0);
        $twenty = (int) round($tithe * 0.2);

        return [
            'from'           => $from,
            'to'             => $to,
            'receipts'       => $receipts,
            'payments'       => $payments,
            'total_receipts' => $this->cedis($totalIn),
            'total_payments' => $this->cedis($totalOut),
            'balance'        => $this->cedis($totalIn - $totalOut),
            'transfers'      => $transfers,
            'moves'          => $moves,
            // The 80% share is what is left after the 20%, so the two always add up.
            'tithe'          => ['total' => $this->cedis($tithe), 'eighty' => $this->cedis($tithe - $twenty), 'twenty' => $this->cedis($twenty)],
            'checks'         => [
                'no_ledger_entry'            => $this->withoutLedgerEntry($from, $to),
                'income_on_expense_account'  => $this->incomeOnExpenseAccounts($from, $to),
                'payments_on_income_account' => $this->paymentsOnIncomeAccounts($payments, $accounts),
                'outside_accounts'           => $this->outsideAccounts($outside, $accounts, $transactions),
            ],
        ];
    }

    /** @return Collection<int, array> the payment rows of a built report that are loan repayments */
    public static function loanRepayments(array $report): Collection
    {
        return collect($report['payments'])->flatMap(fn (array $line) => $line['rows'])
            ->where('source_type', 'loan_repayment')->values();
    }

    /** The money an entry moved from one cash or bank account to another, if it did. */
    private function transfer(JournalEntry $entry, Collection $cashLines, Collection $accounts): ?array
    {
        $in = $cashLines->filter(fn ($l) => $this->pesewas($l->debit) > 0);
        $out = $cashLines->filter(fn ($l) => $this->pesewas($l->credit) > 0);
        if ($in->isEmpty() || $out->isEmpty()) {
            return null;
        }
        $names = fn (Collection $lines) => $lines->map(fn ($l) => $accounts[$l->account_id]->name)->unique()->implode(', ');

        return [
            'date'        => $entry->entry_date->toDateString(),
            'from'        => $names($out),
            'to'          => $names($in),
            'amount'      => $this->cedis(min(
                $in->sum(fn ($l) => $this->pesewas($l->debit)),
                $out->sum(fn ($l) => $this->pesewas($l->credit)),
            )),
            'description' => $entry->description,
        ];
    }

    /**
     * An entry's transfers, account by account: what is left of each credited cash account
     * after any payments it made, matched to the debited ones.
     *
     * @return list<array{date: string, from: string, to: string, amount: float}> from and to are account codes
     */
    private function moves(JournalEntry $entry, Collection $cashLines, Collection $otherLines, Collection $accounts): array
    {
        $side = fn (string $column) => $cashLines->map(fn ($l) => [$accounts[$l->account_id]->code, $this->pesewas($l->{$column})])
            ->filter(fn (array $a) => $a[1] > 0)->values()->all();

        $from = $side('credit');
        $to = $side('debit');
        $paid = $otherLines->sum(fn ($l) => max(0, $this->pesewas($l->debit) - $this->pesewas($l->credit)));
        $this->take($from, $paid);   // payments come out first, as in payingAccounts()

        $moves = [];
        while ($from && $to) {
            $part = min($from[0][1], $to[0][1]);
            $moves[] = ['date' => $entry->entry_date->toDateString(), 'from' => $from[0][0], 'to' => $to[0][0], 'amount' => $this->cedis($part)];
            $this->use($from, $part);
            $this->use($to, $part);
        }

        return $moves;
    }

    /** Reduces the first account's remaining pesewas, dropping it when none is left. */
    private function use(array &$accounts, int $pesewas): void
    {
        $accounts[0][1] -= $pesewas;
        if ($accounts[0][1] === 0) {
            array_shift($accounts);
        }
    }

    /**
     * The cash and bank accounts an entry's payments came out of, with how much from each (in
     * pesewas). Where no cash line was credited, the payment was kept back from money coming
     * in, so it came out of the receiving account.
     *
     * @return list<array{string, int}> [account code, pesewas]
     */
    private function payingAccounts(Collection $cashLines, Collection $accounts): array
    {
        $side = $cashLines->contains(fn ($l) => $this->pesewas($l->credit) > 0) ? 'credit' : 'debit';

        return $cashLines->map(fn ($l) => [$accounts[$l->account_id]->code, $this->pesewas($l->{$side})])
            ->filter(fn (array $payer) => $payer[1] > 0)->values()->all();
    }

    /** Takes one payment out of the paying accounts, in order; says which account gave what. */
    private function take(array &$payers, int $pesewas): array
    {
        $portions = [];
        while ($pesewas > 0 && $payers) {
            $part = min($pesewas, $payers[0][1]);
            $portions[] = ['account_code' => $payers[0][0], 'amount' => $this->cedis($part)];
            $pesewas -= $part;
            $payers[0][1] -= $part;
            if ($payers[0][1] === 0) {
                array_shift($payers);
            }
        }
        if ($pesewas > 0) {
            $portions[] = ['account_code' => null, 'amount' => $this->cedis($pesewas)];
        }

        return $portions;
    }

    /** Ids (as keys) of the asset accounts under the cash group, at any depth. */
    private function cashAccountIds(Collection $accounts): array
    {
        $code = config('weekly_report.cash_group_code');
        $group = $accounts->firstWhere('code', $code)
            ?? throw new CashGroupMissing("The cash and bank group (account {$code}) does not exist.");

        $ids = [];
        $parents = [$group->id];
        while ($parents) {
            $parents = $accounts->whereIn('parent_id', $parents)->where('type', 'Asset')
                ->pluck('id')->reject(fn ($id) => isset($ids[$id]))->all();
            $ids += array_fill_keys($parents, true);
        }

        return $ids;
    }

    /**
     * Drops entries that belong to a transaction which is cancelled, pending, deleted or
     * gone (including a loan repayment taken from such a transaction).
     *
     * @return array{Collection, Collection} the entries that count, and their transactions by id
     */
    private function counted(Collection $entries): array
    {
        // Looked up only when there is such an entry: a database without loans has none.
        $repaymentIds = $entries->where('source_type', 'loan_repayment')->pluck('source_id');
        $repayments = $repaymentIds->isEmpty() ? collect() : LoanRepayment::whereIn('id', $repaymentIds)->pluck('transaction_id', 'id');

        $transactions = Transaction::withTrashed()
            ->with(['member' => fn ($q) => $q->withTrashed()])
            ->findMany($entries->where('source_type', 'transaction')->pluck('source_id')->merge($repayments->values())->unique())
            ->filter(fn (Transaction $t) => ! $t->trashed() && $t->status === 'Confirmed')
            ->keyBy('id');

        // A loan repayment's rows keep their own description, so its transaction is only a condition.
        $entries = $entries->filter(fn (JournalEntry $e) => match ($e->source_type) {
            'transaction'    => $transactions->has($e->source_id),
            'loan_repayment' => $transactions->has($repayments->get($e->source_id)),
            default          => true,
        })->values();

        return [$entries, $transactions];
    }

    private function transactionId(JournalEntry $entry): ?int
    {
        return $entry->source_type === 'transaction' ? (int) $entry->source_id : null;
    }

    /**
     * One side of the report: the configured lines that have money, in their saved order,
     * then a line for each other account with money, by account code.
     */
    private function lines(string $side, string $type, array $moved, Collection $accounts): array
    {
        $lines = [];

        foreach (config("weekly_report.{$side}") as $line) {
            $ids = $accounts->filter(fn (Account $a) => in_array($a->code, $line['codes'] ?? [], true)
                || ($a->type === $type && in_array($a->name, $line['names'] ?? [], true)))->keys();

            $rows = [];
            foreach ($ids as $id) {
                array_push($rows, ...($moved[$id] ?? []));
                unset($moved[$id]);
            }
            if ($rows) {
                // A line made of several accounts also shows what each one came to.
                $lines[] = $this->line($line['key'], $line['label'], $rows, count($line['codes'] ?? []) > 1);
            }
        }

        foreach ($accounts->only(array_keys($moved))->sortBy('code') as $account) {
            $lines[] = $this->line(null, $account->name, $moved[$account->id]);
        }

        return $lines;
    }

    private function line(?string $key, string $label, array $rows, bool $split = false): array
    {
        $rows = collect($rows)->sortBy([['date', 'asc'], ['journal_entry_id', 'asc']])->values();

        // Rows not counted are listed with the note but add to nothing: the line stays, at its counted amount
        $counted = $rows->filter(fn (array $r) => $r['counted'] ?? true)->values();
        $left = $rows->reject(fn (array $r) => $r['counted'] ?? true);

        $breakdown = ! $split ? [] : $counted->groupBy('account_code')->sortKeys()
            ->map(fn (Collection $of) => ['account_code' => $of[0]['account_code'], 'account_name' => $of[0]['account_name'], 'amount' => $this->cedis($this->total($of->all()))])
            ->values()->all();

        return [
            'key' => $key, 'label' => $label, 'amount' => $this->cedis($this->total($counted->all())), 'breakdown' => $breakdown, 'rows' => $rows->all(),
            'excluded' => ['count' => $left->count(), 'amount' => $this->cedis($this->total($left->all()))],
        ];
    }

    /** "TOTAL" of a note, or what it leaves out: "TOTAL (excludes 1 entry of 3,200.00)". */
    public static function totalLabel(array $line): string
    {
        $left = $line['excluded'] ?? ['count' => 0, 'amount' => 0];

        return $left['count'] === 0
            ? 'TOTAL'
            : sprintf('TOTAL (excludes %d %s of %s)', $left['count'], $left['count'] === 1 ? 'entry' : 'entries', number_format($left['amount'], 2));
    }

    /** Each line with its note number: N1, N2 and so on, from $first. */
    private function numbered(array $lines, int $first): array
    {
        return array_map(fn (array $line, int $i) => ['note' => 'N' . ($first + $i)] + $line, $lines, array_keys($lines));
    }

    /** Sum of the items' amounts, in pesewas. */
    private function total(array $items): int
    {
        return array_sum(array_map(fn ($i) => $this->pesewas($i['amount']), $items));
    }

    private function pesewas(float|int|string|null $amount): int
    {
        return (int) round((float) $amount * 100);
    }

    private function cedis(int $pesewas): float
    {
        return (float) ($pesewas / 100);
    }

    /** Confirmed transactions in the period that the ledger, and so the report, does not have. */
    private function withoutLedgerEntry(string $from, string $to): array
    {
        return $this->confirmed($from, $to)
            ->whereNotIn('id', JournalEntry::where('source_type', 'transaction')->whereNotNull('source_id')->select('source_id'))
            ->get()
            ->map(fn (Transaction $t) => $this->checkRow($t))
            ->all();
    }

    private function incomeOnExpenseAccounts(string $from, string $to): array
    {
        return $this->confirmed($from, $to)
            ->where('category', 'Income')
            ->whereHas('account', fn ($q) => $q->where('type', 'Expense'))
            ->get()
            ->map(fn (Transaction $t) => $this->checkRow($t))
            ->all();
    }

    private function confirmed(string $from, string $to)
    {
        return Transaction::with('account')
            ->where('status', 'Confirmed')
            ->whereDate('transaction_date', '>=', $from)
            ->whereDate('transaction_date', '<=', $to)
            ->orderBy('transaction_date')->orderBy('id');
    }

    private function checkRow(Transaction $t): array
    {
        return [
            'transaction_id' => $t->id,
            'reference'      => $t->reference,
            'date'           => $t->transaction_date->toDateString(),
            'type'           => $t->type,
            'category'       => $t->category,
            'amount'         => (float) $t->amount,
            'account_code'   => $t->account?->code,
            'account_name'   => $t->account?->name,
        ];
    }

    /** Money shown as paid out of an income account: usually an expense posted to the wrong account. */
    private function paymentsOnIncomeAccounts(array $payments, Collection $accounts): array
    {
        $income = $accounts->where('type', 'Income')->pluck('code')->flip();

        return collect($payments)->flatMap(fn (array $line) => $line['rows'])
            ->filter(fn (array $row) => $income->has($row['account_code']))
            ->sortBy([['date', 'asc'], ['journal_entry_id', 'asc']])
            ->values()->all();
    }

    /**
     * One row per cash or bank account, other than the church's 11 and those left unchecked,
     * that money went into or out of, with the ledger entries that moved it.
     */
    private function outsideAccounts(array $outside, Collection $accounts, Collection $transactions): array
    {
        return $accounts->only(array_keys($outside))->sortBy('code')
            ->map(function (Account $a) use ($outside, $transactions) {
                $moves = $outside[$a->id];

                return [
                    'account_code' => $a->code,
                    'account_name' => $a->name,
                    'money_in'     => $this->cedis(array_sum(array_column($moves, 'in'))),
                    'money_out'    => $this->cedis(array_sum(array_column($moves, 'out'))),
                    'entries'      => array_values(array_map(function (array $move) use ($transactions) {
                        $entry = $move['entry'];
                        $tx = $transactions->get($this->transactionId($entry));

                        return [
                            'date'             => $entry->entry_date->toDateString(),
                            'reference'        => $tx?->reference ?? $entry->reference,
                            'description'      => $tx?->description ?: $entry->description,
                            'source_type'      => $entry->source_type,
                            'money_in'         => $this->cedis($move['in']),
                            'money_out'        => $this->cedis($move['out']),
                            'transaction_id'   => $tx?->id,
                            'journal_entry_id' => $entry->id,
                        ];
                    }, $moves)),
                ];
            })
            ->values()->all();
    }
}
