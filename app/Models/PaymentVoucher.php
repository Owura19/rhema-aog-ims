<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PaymentVoucher extends Model
{
    /**
     * The category for money moved between the church's own cash and bank accounts. Such a
     * voucher moves it from cash_account_id to account_id, has no transaction, and posts one
     * 'bank_transfer' journal entry whose source_id is the voucher's id.
     */
    public const TRANSFER = 'Transfer';

    public const ENTRY_SOURCE = 'bank_transfer';

    protected $fillable = [
        'voucher_no', 'paper_voucher_no', 'voucher_date', 'payee', 'description',
        'category', 'account_id', 'cash_account_id',
        'amount', 'payment_method', 'cheque_number',
        'status',
        'prepared_by', 'approved_by', 'approved_at',
        'paid_by', 'paid_at', 'transaction_id', 'notes',
    ];

    protected $casts = [
        'voucher_date' => 'date',
        'amount'       => 'decimal:2',
        'approved_at'  => 'datetime',
        'paid_at'      => 'datetime',
    ];

    // ── RELATIONSHIPS ─────────────────────────────────────────
    public function account()      { return $this->belongsTo(Account::class, 'account_id'); }
    public function cashAccount()  { return $this->belongsTo(Account::class, 'cash_account_id'); }
    public function preparedBy()   { return $this->belongsTo(User::class, 'prepared_by'); }
    public function approvedBy()   { return $this->belongsTo(User::class, 'approved_by'); }
    public function paidBy()       { return $this->belongsTo(User::class, 'paid_by'); }
    public function transaction()  { return $this->belongsTo(Transaction::class, 'transaction_id'); }

    // ── HELPERS ───────────────────────────────────────────────
    public function getIsTransferAttribute(): bool { return $this->category === self::TRANSFER; }

    /** The voucher that posted a journal entry, if a transfer voucher did. */
    public static function forEntry(?JournalEntry $entry): ?self
    {
        if (! $entry || $entry->source_type !== self::ENTRY_SOURCE || ! $entry->source_id) {
            return null;
        }

        return static::where('category', self::TRANSFER)->find($entry->source_id);
    }

    /** A paid transfer's journal entry. */
    public function transferEntry(): ?JournalEntry
    {
        return $this->is_transfer
            ? JournalEntry::where('source_type', self::ENTRY_SOURCE)->where('source_id', $this->id)->first()
            : null;
    }

    public function getStatusColorAttribute(): string
    {
        return [
            'Pending'   => '#d97706',
            'Approved'  => '#2563eb',
            'Paid'      => '#16a34a',
            'Rejected'  => '#dc2626',
            'Cancelled' => '#6b7280',
        ][$this->status] ?? '#6b7280';
    }

    public function getCanApproveAttribute(): bool { return $this->status === 'Pending'; }
    public function getCanPayAttribute(): bool     { return $this->status === 'Approved'; }
}