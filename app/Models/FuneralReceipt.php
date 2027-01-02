<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One receipt for a funeral dues payment. Written only by FuneralReceiptRecorder (forceFill), never edited except to void. */
class FuneralReceipt extends Model
{
    protected $guarded = ['*'];

    protected $casts = ['payment_date' => 'date', 'total' => 'decimal:2', 'snapshot' => 'array', 'voided_at' => 'datetime'];
}
