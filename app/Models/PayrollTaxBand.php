<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One PAYE band: the next `band_width` cedis of taxable income at `rate_pct` (null width = the rest). */
class PayrollTaxBand extends Model
{
    public $timestamps = false;

    protected $fillable = ['band_set_id', 'position', 'band_width', 'rate_pct'];

    protected $casts = ['band_width' => 'decimal:2', 'rate_pct' => 'decimal:4'];

    public function bandSet()
    {
        return $this->belongsTo(PayrollTaxBandSet::class, 'band_set_id');
    }
}
