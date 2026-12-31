<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A bereavement the board levied for. */
class FuneralEvent extends Model
{
    protected $fillable = ['deceased_name', 'date_of_death', 'date_recorded', 'levy_amount', 'notes', 'origin', 'status', 'raised_by'];

    protected $casts = ['date_of_death' => 'date', 'date_recorded' => 'date', 'levy_amount' => 'decimal:2'];

    public function levyPayments(): HasMany
    {
        return $this->hasMany(FuneralLevyPayment::class);
    }
}
