<?php

namespace App\Services;

use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Services\Loans\LoanService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The starting (brought forward) balance of each cash and bank account, kept in the ledger as
 * one entry per account: Dr the account / Cr Opening Balance Equity, with source_type
 * 'opening_balance' and source_id the account's id. The weekly report leaves such entries
 * out of receipts and payments. Saving corrects that entry in place and touches no other.
 */
class OpeningBalances
{
    public const SOURCE = 'opening_balance';

    public function __construct(private LedgerService $ledger, private LoanService $loans) {}

    /** The cash and bank accounts: the asset accounts under the CURRENT ASSETS group (1000). */
    public function accounts(): Collection
    {
        $group = Account::where('code', '1000')->first();

        return $group
            ? Account::where('parent_id', $group->id)->where('type', 'Asset')->where('is_group', false)->orderBy('sort_order')->orderBy('code')->get()
            : collect();
    }

    /** @return array<int, array{pesewas: int, date: string}> account id => its saved opening balance */
    public function current(): array
    {
        return $this->entries($this->accounts()->pluck('id')->all())
            ->mapWithKeys(fn (JournalEntry $e) => [(int) $e->source_id => [
                'pesewas' => $e->lines->where('account_id', $e->source_id)->sum(fn ($l) => $this->pesewas($l->debit) - $this->pesewas($l->credit)),
                'date'    => $e->entry_date->toDateString(),
            ]])
            ->all();
    }

    /**
     * Makes each given account's opening balance what is asked: added, corrected, or removed
     * when zero. Accounts not given are left as they are.
     *
     * @param  array<int, int>  $amounts  account id => pesewas
     * @return array{added: int, changed: int, removed: int}
     */
    public function save(array $amounts, string $date): array
    {
        return DB::transaction(function () use ($amounts, $date) {
            // Locked, so that two saves at once cannot both add an entry for an account.
            $accounts = Account::whereIn('id', array_keys($amounts))->lockForUpdate()->get()->keyBy('id');
            $saved = $this->entries($accounts->keys()->all())->groupBy('source_id');
            $result = ['added' => 0, 'changed' => 0, 'removed' => 0];

            foreach ($accounts as $id => $account) {
                $pesewas = $amounts[$id];
                $existing = $saved->get($id, collect());
                $entry = $existing->shift();
                $existing->each(fn (JournalEntry $extra) => $this->remove($extra));

                if ($pesewas === 0) {
                    if ($entry) {
                        $this->remove($entry);
                        $result['removed']++;
                    }

                    continue;
                }

                $this->refuseAnotherOpeningEntry($account);
                $equity = $this->loans->openingEquityAccount();
                $amount = $pesewas / 100;
                $lines = [
                    ['account_id' => $account->id, 'debit' => $amount, 'credit' => 0],
                    ['account_id' => $equity->id, 'debit' => 0, 'credit' => $amount],
                ];
                $description = "Opening balance — {$account->code} {$account->name}";

                if (! $entry) {
                    $this->ledger->postEntry($lines, $date, $description, self::SOURCE, $account->id);
                    $result['added']++;
                } elseif (! $this->same($entry, $account->id, $equity->id, $pesewas, $date)) {
                    $entry->update(['entry_date' => $date, 'description' => $description]);
                    $entry->lines()->delete();
                    foreach ($lines as $line) {
                        JournalLine::create($line + ['journal_entry_id' => $entry->id]);
                    }
                    $result['changed']++;
                }
            }

            return $result;
        });
    }

    /** This screen's entries for the accounts, oldest first. */
    private function entries(array $accountIds): Collection
    {
        return JournalEntry::with('lines')->where('source_type', self::SOURCE)->whereIn('source_id', $accountIds)->orderBy('id')->get();
    }

    /** An opening entry made some other way would be counted twice beside a new one. */
    private function refuseAnotherOpeningEntry(Account $account): void
    {
        $other = JournalEntry::where('source_type', self::SOURCE)
            ->where(fn ($q) => $q->whereNull('source_id')->orWhere('source_id', '!=', $account->id))
            ->whereHas('lines', fn ($q) => $q->where('account_id', $account->id))
            ->first();

        if ($other) {
            throw ValidationException::withMessages(["amounts.{$account->id}" => "{$account->code} {$account->name} already has an opening entry "
                . "({$other->reference}) that was not made on this screen. Remove it first, or leave this account blank."]);
        }
    }

    private function same(JournalEntry $entry, int $accountId, int $equityId, int $pesewas, string $date): bool
    {
        $line = fn (int $id) => $entry->lines->firstWhere('account_id', $id);

        return $entry->entry_date->toDateString() === $date
            && $entry->lines->count() === 2
            && $this->pesewas($line($accountId)?->debit) === $pesewas
            && $this->pesewas($line($equityId)?->credit) === $pesewas;
    }

    private function remove(JournalEntry $entry): void
    {
        $entry->lines()->delete();
        $entry->delete();
    }

    private function pesewas(float|string|null $amount): int
    {
        return (int) round((float) $amount * 100);
    }
}
