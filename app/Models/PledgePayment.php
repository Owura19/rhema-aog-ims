<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
class PledgePayment extends Model
{
    use SoftDeletes;

    /**
     * Set to true before delete() when the finance transaction must survive, e.g. a Harvest
     * transaction edited into something else. Not a column.
     */
    public bool $keepTransaction = false;

    protected $fillable = [
        'pledge_id',
        'amount',
        'payment_date',
        'payment_method',
        'transaction_id',
        'notes',
        'recorded_by',
    ];
    protected $casts = [
        'payment_date' => 'date',
        'amount'       => 'decimal:2',
        'pledge_increase' => 'decimal:2',   // not fillable: only HarvestLinker sets it
    ];
    // ── RELATIONSHIPS ───────────────────────────────────────────
    public function pledge()
    {
        return $this->belongsTo(Pledge::class);
    }
    public function transaction()
    {
        return $this->belongsTo(Transaction::class);
    }
    public function recordedBy()
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
    // ── DEFAULT CASH/BANK ACCOUNT PER PAYMENT METHOD ────────────
    // (matches the manual Record Transaction form's typical choice for each method)
    public static function defaultCashAccountId(?string $paymentMethod): ?int
    {
        return match ($paymentMethod) {
            'Cash', 'Mobile Money', 'Other' => \App\Models\Account::where('code', '1100')->value('id'), // Cash on Hand
            'Bank Transfer', 'Cheque'       => \App\Models\Account::where('code', '1200')->value('id'), // Bank Account
            default                          => \App\Models\Account::where('code', '1100')->value('id'),
        };
    }
    // ── AUTO-POST TO FINANCE + UPDATE PLEDGE STATUS ─────────────
    protected static function booted(): void
    {
        // When a payment is recorded, create a matching income transaction
        // (and post the double-entry) so it flows into finance reports,
        // the Chart of Accounts, and gets a printable receipt.
        static::created(function ($payment) {
            if (!$payment->transaction_id) {
                $pledge = $payment->pledge;
                if ($pledge) {
                    // Every pledge payment is harvest money: 4300 Harvest Proceeds, whatever the
                    // pledge's purpose (the church takes only Harvest pledges).
                    $accountId = \App\Models\Account::where('code', '4300')->value('id');
                    $cashAccountId = self::defaultCashAccountId($payment->payment_method);

                    $purposeName = optional($pledge->purpose)->name;
                    $desc = "Pledge payment — {$pledge->reference}" . ($purposeName ? " ({$purposeName})" : '');

                    $transaction = \App\Models\Transaction::create([
                        'type'             => 'Harvest',
                        'account_id'       => $accountId,
                        'category'         => 'Income',
                        'amount'           => $payment->amount,
                        'member_id'        => $pledge->member_id,
                        'payer_name'       => $pledge->pledger_label,
                        'transaction_date' => $payment->payment_date,
                        'payment_method'   => $payment->payment_method,
                        'status'           => 'Confirmed',
                        'description'      => $desc,
                        'recorded_by'      => $payment->recorded_by,
                    ]);

                    if ($accountId && $cashAccountId) {
                        $ledger = new \App\Services\LedgerService();
                        $ledger->postIncome(
                            (float) $payment->amount,
                            $accountId,
                            $cashAccountId,
                            $payment->payment_date,
                            $desc,
                            'transaction',
                            $transaction->id
                        );
                    }

                    $payment->transaction_id = $transaction->id;
                    $payment->saveQuietly();

                    // Marks it as the pledge's own payment (the Finance edit page keeps it attached)
                    \App\Models\HarvestLinkEvent::create([
                        'action' => 'link', 'source' => \App\Models\HarvestLinkEvent::SOURCE_PLEDGE_PAGE,
                        'transaction_id' => $transaction->id, 'pledge_payment_id' => $payment->id,
                        'pledge_id' => $pledge->id, 'harvest_id' => $pledge->harvest_id, 'user_id' => $payment->recorded_by,
                    ]);

                    // In case a loan counts this type: its entry exists now
                    app(\App\Services\Loans\LoanService::class)->syncTransaction($transaction);
                }
            }
            $pledge = $payment->pledge;
            if ($pledge && $pledge->isGiver()) {
                // A giver pledge's pledged amount is what was given.
                $pledge->amount_pledged = (float) $pledge->amount_pledged + (float) $payment->amount;
                $pledge->save();
            }
            optional($pledge)->refreshStatus();
        });
        static::updated(function ($payment) {
            $pledge = $payment->pledge;
            if ($pledge && $pledge->isGiver() && $payment->wasChanged('amount')) {
                $delta = (float) $payment->amount - (float) $payment->getOriginal('amount');
                $pledge->amount_pledged = (float) $pledge->amount_pledged + $delta;
                $pledge->save();
            } elseif ($pledge && $payment->wasChanged('amount')) {
                // A lower amount takes back what is no longer needed of an accepted increase
                app(\App\Services\HarvestLinker::class)->settleIncreases($pledge, $payment);
                $pledge->refresh();
            }
            optional($pledge)->refreshStatus();
        });
        static::deleted(function ($payment) {
            // Also void the linked finance transaction so totals stay correct.
            // (Already-voided transactions don't load here, so this never loops
            // back from Transaction's own deleted hook.)
            if (! $payment->keepTransaction && $payment->transaction) {
                $payment->transaction->delete();
            }
            $pledge = $payment->pledge;
            if ($pledge && $pledge->isGiver()) {
                $pledge->amount_pledged = max(0, (float) $pledge->amount_pledged - (float) $payment->amount);
                if ($pledge->amount_pledged <= 0 && ! $pledge->payments()->exists()) {
                    $pledge->save();
                    $pledge->delete();   // nothing left on it

                    return;
                }
                $pledge->save();
            } elseif ($pledge) {
                // Deleted, voided or unlinked: its accepted increase comes back off
                app(\App\Services\HarvestLinker::class)->settleIncreases($pledge, $payment);
                $pledge->refresh();
            }
            optional($pledge)->refreshStatus();
        });
    }
}
