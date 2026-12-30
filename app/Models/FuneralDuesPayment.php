<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One monthly dues payment. Standalone: no ledger posting, no receipt text. */
class FuneralDuesPayment extends Model
{
    protected $fillable = [
        'funeral_membership_id', 'period', 'amount', 'payment_date', 'payment_method', 'payment_number',
        'receipt_number', 'status', 'void_reason', 'voided_at', 'notes',
    ];

    protected $casts = ['amount' => 'decimal:2', 'payment_date' => 'date', 'voided_at' => 'datetime'];

    public function membership(): BelongsTo
    {
        return $this->belongsTo(FuneralMembership::class, 'funeral_membership_id');
    }
}
