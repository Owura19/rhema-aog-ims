<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;

class Transaction extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
    'reference',
    'type',
    'subcategory',
    'account_id',
    'category',
    'amount',
    'currency',
    'member_id',
    'payer_name',
    'transaction_date',
    'church_service_id',
    'payment_method',
    'mobile_money_number',
    'cheque_number',
    'bank_name',
    'status',
    'description',
    'receipt_number',
    'recorded_by',
];

    protected $casts = [
        'transaction_date' => 'date',
        'amount'           => 'decimal:2',
        'weekly_report_excluded' => 'boolean',   // a payment the Weekly Report lists but does not count
    ];

    // ── RELATIONSHIPS ──────────────────────────────────────

    public function member()
    {
        return $this->belongsTo(Member::class);
    }

    public function churchService()
    {
        return $this->belongsTo(ChurchService::class);
    }

    public function recordedBy()
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function account()
    {
        return $this->belongsTo(Account::class);
    }

    // ── ACCESSORS ──────────────────────────────────────────

    public function getFormattedAmountAttribute(): string
    {
        return 'GHS ' . number_format($this->amount, 2);
    }

    public function getPayerLabelAttribute(): string
    {
        if ($this->member) {
            return $this->member->full_name;
        }
        return $this->payer_name ?? 'Anonymous';
    }

    // ── AUTO GENERATE REFERENCE ────────────────────────────

    protected static function booted(): void
    {
        static::creating(function ($transaction) {
            if (empty($transaction->reference)) {
                $latest = static::withTrashed()->latest('id')->first();
                $nextId = $latest ? $latest->id + 1 : 1;
                $transaction->reference = 'TXN-' . str_pad($nextId, 5, '0', STR_PAD_LEFT);
            }
        });
        // One line of a receipt for several payments: who paid, when and how belong to the
        // receipt, whichever screen the change comes from.
        static::updating(function ($transaction) {
            if (array_intersect(array_keys($transaction->getDirty()), \App\Services\Finance\ReceiptLine::LOCKED)
                && ($receipt = PaymentReceipt::of($transaction))) {
                throw \Illuminate\Validation\ValidationException::withMessages(['receipt_line' => \App\Services\Finance\ReceiptLine::lockedMessage($receipt)]);
            }
        });

        // Keep the ledger in sync — voiding a transaction must also remove
        // its journal entry (matches how vouchers already behave).
        static::deleted(function ($transaction) {
            (new \App\Services\LedgerService())->removeForSource('transaction', $transaction->id);

            // A pledge payment recorded through this transaction goes with it, so the
            // pledge (and harvest) totals never count money Finance has voided. The
            // payment's own deleted hook won't touch this transaction again: it is
            // already soft-deleted, so $payment->transaction no longer loads.
            PledgePayment::where('transaction_id', $transaction->id)->get()->each->delete();

            // A voided repayment stops counting towards its loan.
            app(\App\Services\Loans\LoanService::class)->syncTransaction($transaction);
        });

        // Loans counting this type (e.g. Project Offering, Harvest) follow every change. Where
        // the transaction's own ledger entry is posted after saving (Record Transaction, edits),
        // the caller syncs again once it exists, so the "received into" account is known.
        static::saved(function ($transaction) {
            app(\App\Services\Loans\LoanService::class)->syncTransaction($transaction);
        });
    }

    // ── SCOPES ─────────────────────────────────────────────

    public function scopeIncome($query)
    {
        return $query->where('category', 'Income');
    }

    public function scopeExpense($query)
    {
        return $query->where('category', 'Expense');
    }

    public function scopeThisMonth($query)
    {
        return $query->whereMonth('transaction_date', now()->month)
                     ->whereYear('transaction_date', now()->year);
    }

    public function scopeThisYear($query)
    {
        return $query->whereYear('transaction_date', now()->year);
    }
}