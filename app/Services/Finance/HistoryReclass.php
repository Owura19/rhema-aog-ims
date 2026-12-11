<?php

namespace App\Services\Finance;

use App\Models\Account;
use App\Models\FinanceHistoryImport;
use App\Models\JournalEntry;
use App\Services\LedgerService;
use App\Services\OpeningBalances;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Moves the imported Jan to Jun 2026 surplus out of 3200 Opening Balance Equity into 3100 Accumulated Fund with ONE
 * journal entry inside equity (Dr 3200 / Cr 3100). It posts no income, expense, cash or loan figure, so assets,
 * liabilities, total equity and Current Period Surplus do not change.
 *
 * Nothing here runs on its own: post() and reverse() are called only from the Super Admin screen, with the amount typed.
 * A posted entry never moves when the history is replaced; the only correction is a reversal entry (never a delete).
 */
class HistoryReclass
{
    public const SOURCE = 'history_reclass';
    public const REVERSAL = 'history_reclass_reversal';
    public const FUND_CODE = '3100';
    public const OPENING_EQUITY_CODE = '3200';

    public function __construct(private LedgerService $ledger, private FinanceHistorySurplus $surplus, private FinanceHistoryImporter $importer) {}

    /** The posted entry that has not been reversed, if any. */
    public function active(): ?JournalEntry
    {
        return JournalEntry::with('lines')->where('source_type', self::SOURCE)
            ->whereNotIn('id', JournalEntry::where('source_type', self::REVERSAL)->whereNotNull('source_id')->select('source_id'))
            ->orderBy('id')->first();
    }

    /** Pesewas this reclassification has moved into 3100 by the end of $asOf (posted entries less reversals); 0 when none. */
    public function movedBy(string $asOf): int
    {
        $fund = Account::where('code', self::FUND_CODE)->value('id');
        if (! $fund) {
            return 0;
        }
        $sum = fn (string $type) => (int) round((float) DB::table('journal_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.source_type', $type)->whereDate('e.entry_date', '<=', $asOf)->where('l.account_id', $fund)
            ->selectRaw('COALESCE(SUM(l.credit - l.debit), 0) as net')->value('net') * 100);

        return $sum(self::SOURCE) + $sum(self::REVERSAL);   // the reversal's lines are the opposite way round
    }

    /** What the screen shows before anything is pressed. */
    public function preview(): array
    {
        $active = $this->active();
        $import = FinanceHistoryImport::active()->orderByDesc('id')->first();
        $amount = $this->surplus->pesewas();
        $date = JournalEntry::where('source_type', OpeningBalances::SOURCE)->min('entry_date');
        $date = $date ? substr((string) $date, 0, 10) : null;
        $equity = Account::where('code', self::OPENING_EQUITY_CODE)->first();
        $fund = Account::where('code', self::FUND_CODE)->first();

        $problem = null;
        if ($active) {
            $problem = 'Already posted.';
        } elseif (! $import || $amount === null) {
            $problem = 'Import the half-year figures first: there is no history to reclassify.';
        } elseif ($amount <= 0) {
            $problem = 'The imported surplus is zero or a deficit, so there is nothing to reclassify.';
        } elseif (! $date) {
            $problem = 'There is no opening balance entry yet. Save the Opening Balances first: the entry takes their date.';
        } elseif (! $equity) {
            $problem = 'Account 3200 Opening Balance Equity does not exist, so there is nothing to move.';
        }

        $now3200 = $equity ? $this->balance($equity) : 0;
        $now3100 = $fund ? $this->balance($fund) : 0;

        return [
            'active'  => $active,
            'posted'  => $active ? $this->amountOf($active) : null,
            'current' => $amount,
            'import'  => $import,
            'date'    => $date,
            'problem' => $problem,
            'can'     => $problem === null,
            'before'  => ['3200' => $now3200, '3100' => $now3100],
            'after'   => ['3200' => $now3200 - (int) $amount, '3100' => $now3100 + (int) $amount],
            'differs' => $active && $amount !== null && $this->amountOf($active) !== $amount,
        ];
    }

    /** Posts the one entry. The typed amount must equal the imported surplus exactly. */
    public function post(string $typed): JournalEntry
    {
        return DB::transaction(function () use ($typed) {
            // Locked, so that two posts at once cannot both find "nothing posted yet".
            Account::whereIn('code', [self::FUND_CODE, self::OPENING_EQUITY_CODE])->lockForUpdate()->get();

            $p = $this->preview();
            $this->refuse($p['problem']);
            $this->refuse($this->importer->pesewas($typed) === $p['current']
                ? null
                : 'The amount you typed does not match the imported surplus (' . $this->importer->cedis($p['current']) . '). Nothing was posted.', 'amount');

            $fund = $this->fund();
            $equity = Account::where('code', self::OPENING_EQUITY_CODE)->sole();
            $amount = $p['current'] / 100;

            return $this->ledger->postEntry([
                ['account_id' => $equity->id, 'debit' => $amount, 'credit' => 0],
                ['account_id' => $fund->id, 'debit' => 0, 'credit' => $amount],
            ], $p['date'], 'Reclassify the Jan-Jun 2026 surplus (per half-year report) from 3200 Opening Balance Equity to 3100 Accumulated Fund', self::SOURCE, $p['import']->id);
        });
    }

    /** Posts the opposite entry, dated today. Both entries stay in the journal. */
    public function reverse(string $typed): JournalEntry
    {
        return DB::transaction(function () use ($typed) {
            Account::whereIn('code', [self::FUND_CODE, self::OPENING_EQUITY_CODE])->lockForUpdate()->get();

            $entry = $this->active();
            $this->refuse($entry ? null : 'There is no posted reclassification to reverse.');
            $posted = $this->amountOf($entry);
            $this->refuse($this->importer->pesewas($typed) === $posted
                ? null
                : 'The amount you typed does not match the posted entry (' . $this->importer->cedis($posted) . '). Nothing was reversed.', 'amount');

            $fund = $this->fund();
            $equity = Account::where('code', self::OPENING_EQUITY_CODE)->sole();
            $amount = $posted / 100;
            $date = max(now()->toDateString(), $entry->entry_date->toDateString());

            return $this->ledger->postEntry([
                ['account_id' => $fund->id, 'debit' => $amount, 'credit' => 0],
                ['account_id' => $equity->id, 'debit' => 0, 'credit' => $amount],
            ], $date, "Reversal of {$entry->reference}: the Jan-Jun 2026 surplus is back in 3200 Opening Balance Equity", self::REVERSAL, $entry->id);
        });
    }

    /** 3100 Accumulated Fund: found, or created under the Equity group. A 3100 that cannot be posted to is refused, not changed. */
    public function fund(): Account
    {
        $fund = Account::where('code', self::FUND_CODE)->first();
        if (! $fund) {
            $group = Account::where('code', '3000')->first();

            return Account::create(['code' => self::FUND_CODE, 'name' => 'Accumulated Fund', 'type' => 'Equity', 'parent_id' => $group?->id,
                'is_group' => false, 'is_active' => true, 'sort_order' => 3010]);
        }
        if ($fund->is_group || ! $fund->is_active || $fund->type !== 'Equity') {
            $this->refuse('Account 3100 Accumulated Fund cannot be posted to: it must be an active Equity account that is not a group. Nothing was posted.');
        }

        return $fund;
    }

    /** The amount an entry moved, in pesewas (the credit it made to 3100, or the debit of a reversal's 3100 line). */
    private function amountOf(JournalEntry $entry): int
    {
        $fund = Account::where('code', self::FUND_CODE)->value('id');
        $line = $entry->lines->firstWhere('account_id', $fund);

        return (int) round(((float) $line->credit ?: (float) $line->debit) * 100);
    }

    /** Equity balance in its natural sign (credit less debit), in pesewas, over the whole journal. */
    private function balance(Account $account): int
    {
        $net = DB::table('journal_lines')->where('account_id', $account->id)->selectRaw('COALESCE(SUM(credit - debit), 0) as net')->value('net');

        return (int) round((float) $net * 100);
    }

    private function refuse(?string $message, string $key = 'reclass'): void
    {
        if ($message) {
            throw ValidationException::withMessages([$key => $message]);
        }
    }
}
