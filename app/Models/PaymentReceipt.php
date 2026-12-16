<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One receipt for several payments recorded together. The money is in its lines: ordinary
 * transactions that carry this receipt's number in receipt_number.
 */
class PaymentReceipt extends Model
{
    protected $fillable = ['number', 'form_token', 'created_by'];

    public static function numberFor(int $id): string
    {
        return 'RCT-' . str_pad((string) $id, 5, '0', STR_PAD_LEFT);
    }

    /** The receipt a transaction is a line of, or null for a payment recorded on its own. */
    public static function of(Transaction $transaction): ?self
    {
        $number = (string) $transaction->receipt_number;

        return str_starts_with($number, 'RCT-') ? static::where('number', $number)->first() : null;
    }

    /** The lines that still stand (voided ones are soft-deleted). */
    public function lines()
    {
        return $this->hasMany(Transaction::class, 'receipt_number', 'number')->orderBy('id');
    }
}
