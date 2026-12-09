<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Audit row: harvest money linked to / unlinked from a pledge (see the migration). */
class HarvestLinkEvent extends Model
{
    public const SOURCE_REVIEW = 'review';
    public const SOURCE_FINANCE_FORM = 'finance_form';
    public const SOURCE_PLEDGE_PAGE = 'pledge_page';   // a payment recorded on the pledge's own page

    protected $fillable = [
        'action', 'source', 'transaction_id', 'pledge_payment_id', 'pledge_id', 'harvest_id',
        'giver_created', 'member_claimed', 'user_id',
    ];

    protected $casts = [
        'giver_created'  => 'boolean',
        'member_claimed' => 'boolean',
    ];

    public function transaction()
    {
        return $this->belongsTo(Transaction::class)->withTrashed();
    }

    public function pledge()
    {
        return $this->belongsTo(Pledge::class)->withTrashed();
    }

    public function harvest()
    {
        return $this->belongsTo(Harvest::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Was this payment recorded on the pledge's own page? Such a payment is the pledge's own
     * money: Finance may correct its amount, date and method, but not detach it.
     */
    public static function isPledgePagePayment(int $paymentId): bool
    {
        return static::where('pledge_payment_id', $paymentId)->where('action', 'link')->latest('id')->value('source') === self::SOURCE_PLEDGE_PAGE;
    }

    /** The review-page link event behind a payment that is still linked, if any. */
    public static function activeReviewLink(int $paymentId): ?self
    {
        $latest = static::where('pledge_payment_id', $paymentId)->latest('id')->first();

        return $latest && $latest->action === 'link' && $latest->source === self::SOURCE_REVIEW ? $latest : null;
    }
}
