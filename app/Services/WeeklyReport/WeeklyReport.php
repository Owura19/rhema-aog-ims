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
use RuntimeException;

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
     *     receipts: list<array{key: ?string, label: string, amount: float, rows: list<array>}>,
     *     payments: list<array{key: ?string, label: string, amount: float, rows: list<array>}>,
     *     total_receipts: float, total_payments: float, balance: float,
     *     tithe: array{total: float, eighty: float, twenty: float},
     *     checks: array{no_ledger_entry: list<array>, income_on_expense_account: list<array>, outside_accounts: list<array>}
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

        $vouchers = PaymentVoucher::whereIn('transaction_id', $transactions->keys())->pluck('voucher_no', 'transaction_id');

        $moved = ['receipts' => [], 'payments' => []];   // side => account id => detail rows
        $outside = [];                                    // account id => money in/out, in pesewas

        foreach ($entries as $entry) {
            [$cashLines, $otherLines] = $entry->lines->partition(fn ($l) => isset($cash[$l->account_id]));
            if ($cashLines->isEmpty() || $otherLines->contains(fn ($l) => $openingEquity->has($l->account_id))) {
                continue;
            }

            foreach ($cashLines as $line) {
                $account = $accounts[$line->account_id];
                if (! in_array($account->code, config('weekly_report.church_accounts'), true)) {
                    $outside[$account->id] ??= ['in' => 0, 'out' => 0, 'entries' => []];
                    $outside[$account->id]['in'] += $this->pesewas($line->debit);
                    $outside[$account->id]['out'] += $this->pesewas($line->credit);
                    $outside[$account->id]['entries'][$entry->id] = true;
                }
            }

            if ($entry->source_type === 'bank_transfer') {
                continue;
            }

            $tx = $transactions->get($this->transactionId($entry));

            foreach ($otherLines as $line) {
                $net = $this->pesewas($line->credit) - $this->pesewas($line->debit);
                if ($net === 0) {
                    continue;
                }
                $account = $accounts[$line->account_id];

                $moved[$net > 0 ? 'receipts' : 'payments'][$account->id][] = [
                    'date'             => $entry->entry_date->toDateString(),
                    'description'      => $tx?->description ?: $entry->description,
                    'voucher_no'       => $tx ? $vouchers->get($tx->id) : null,
                    'giver'            => $tx?->member?->full_name ?: $tx?->payer_name,
                    'amount'           => $this->cedis(abs($net)),
                    'account_code'     => $account->code,
                    'account_name'     => $account->name,
                    'transaction_id'   => $tx?->id,
                    'journal_entry_id' => $entry->id,
                ];
            }
        }

        $receipts = $this->lines('receipts', 'Income', $moved['receipts'], $accounts);
        $payments = $this->lines('payments', 'Expense', $moved['payments'], $accounts);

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
            // The 80% share is what is left after the 20%, so the two always add up.
            'tithe'          => ['total' => $this->cedis($tithe), 'eighty' => $this->cedis($tithe - $twenty), 'twenty' => $this->cedis($twenty)],
            'checks'         => [
                'no_ledger_entry'           => $this->withoutLedgerEntry($from, $to),
                'income_on_expense_account' => $this->incomeOnExpenseAccounts($from, $to),
                'outside_accounts'          => $this->outsideAccounts($outside, $accounts),
            ],
        ];
    }

    /** Ids (as keys) of the asset accounts under the cash group, at any depth. */
    private function cashAccountIds(Collection $accounts): array
    {
        $code = config('weekly_report.cash_group_code');
        $group = $accounts->firstWhere('code', $code)
            ?? throw new RuntimeException("The cash and bank group (account {$code}) does not exist.");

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
                $lines[] = $this->line($line['key'], $line['label'], $rows);
            }
        }

        foreach ($accounts->only(array_keys($moved))->sortBy('code') as $account) {
            $lines[] = $this->line(null, $account->name, $moved[$account->id]);
        }

        return $lines;
    }

    private function line(?string $key, string $label, array $rows): array
    {
        $rows = collect($rows)->sortBy([['date', 'asc'], ['journal_entry_id', 'asc']])->values()->all();

        return ['key' => $key, 'label' => $label, 'amount' => $this->cedis($this->total($rows)), 'rows' => $rows];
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

    /** One row per cash or bank account outside the church's 11 that money went into or out of. */
    private function outsideAccounts(array $outside, Collection $accounts): array
    {
        return $accounts->only(array_keys($outside))->sortBy('code')
            ->map(fn (Account $a) => [
                'account_code' => $a->code,
                'account_name' => $a->name,
                'money_in'     => $this->cedis($outside[$a->id]['in']),
                'money_out'    => $this->cedis($outside[$a->id]['out']),
                'entries'      => count($outside[$a->id]['entries']),
            ])
            ->values()->all();
    }
}
