<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class JournalEntry extends Model
{
    protected $fillable = [
        'entry_date',
        'description',
        'reference',
        'source_type',
        'source_id',
        'created_by',
    ];

    protected $casts = [
        'entry_date' => 'date',
    ];

    public function lines()
    {
        return $this->hasMany(JournalLine::class);
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    // Total debits and credits for this entry (should always be equal)
    public function getTotalDebitAttribute(): float
    {
        return (float) $this->lines->sum('debit');
    }

    public function getTotalCreditAttribute(): float
    {
        return (float) $this->lines->sum('credit');
    }

    /** A readable name for where the entry came from. */
    public function getSourceLabelAttribute(): string
    {
        return match ($this->source_type) {
            \App\Services\Finance\HistoryReclass::SOURCE   => 'History reclassification',
            \App\Services\Finance\HistoryReclass::REVERSAL => 'History reclassification (reversal)',
            default => ucfirst($this->source_type ?? 'system'),
        };
    }

    public function getIsBalancedAttribute(): bool
    {
        return round($this->total_debit, 2) === round($this->total_credit, 2);
    }
}