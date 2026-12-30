<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One member's levy for one funeral event. Standalone: no ledger posting, no receipt text. */
class FuneralLevyPayment extends Model
{
    protected $fillable = [
        'funeral_membership_id', 'funeral_event_id', 'amount', 'payment_date', 'payment_method',
        'receipt_number', 'status',
    ];

    protected $casts = ['amount' => 'decimal:2', 'payment_date' => 'date'];

    public function membership(): BelongsTo
    {
        return $this->belongsTo(FuneralMembership::class, 'funeral_membership_id');
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(FuneralEvent::class, 'funeral_event_id');
    }
}
