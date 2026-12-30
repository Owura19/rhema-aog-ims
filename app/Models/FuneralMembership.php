<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A person on the funeral board's books. member_id null = the "not yet linked" holding area. */
class FuneralMembership extends Model
{
    protected $fillable = [
        'funeral_member_no', 'member_id', 'linked_at', 'linked_by', 'full_name', 'phone', 'enrolled_date',
        'monthly_dues_amount', 'enrollment_status', 'is_active', 'dues_start', 'withdrawal_date',
        'withdrawal_reason', 'notes', 'import_batch',
    ];

    protected $casts = [
        'linked_at' => 'datetime', 'enrolled_date' => 'date', 'withdrawal_date' => 'date',
        'monthly_dues_amount' => 'decimal:2', 'is_active' => 'boolean',
    ];

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function duesPayments(): HasMany
    {
        return $this->hasMany(FuneralDuesPayment::class);
    }

    public function levyPayments(): HasMany
    {
        return $this->hasMany(FuneralLevyPayment::class);
    }
}
