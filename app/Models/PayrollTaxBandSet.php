<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The monthly PAYE bands in force from a date. */
class PayrollTaxBandSet extends Model
{
    protected $fillable = ['effective_from', 'note', 'created_by'];

    protected $casts = ['effective_from' => 'date'];

    public function bands()
    {
        return $this->hasMany(PayrollTaxBand::class, 'band_set_id')->orderBy('position');
    }
}
