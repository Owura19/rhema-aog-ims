<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * One church text: what was (or was not) sent, to whom, and what happened.
 * Login and password-reset codes are never recorded here.
 */
class SmsLog extends Model
{
    use MassPrunable;

    public const QUEUED = 'queued';
    public const SENT = 'sent';
    public const FAILED = 'failed';
    public const SKIPPED = 'skipped';
    public const UNKNOWN = 'unknown';   // may or may not have been sent: never sent again

    public const STATUSES = [self::QUEUED, self::SENT, self::FAILED, self::SKIPPED, self::UNKNOWN];

    /** Kept this long, then removed by the daily model:prune. */
    public const KEEP_MONTHS = 12;

    protected $fillable = [
        'type', 'member_id', 'phone', 'message', 'segments', 'status', 'skip_reason',
        'provider_message_id', 'error', 'attempts', 'dedupe_key', 'related_type', 'related_id',
    ];

    protected $casts = [
        'segments' => 'integer',
        'attempts' => 'integer',
    ];

    public function member()
    {
        return $this->belongsTo(Member::class)->withTrashed();
    }

    public function related()
    {
        return $this->morphTo();
    }

    /** "*********123": only the last three digits are ever shown on screen. */
    public function getMaskedPhoneAttribute(): string
    {
        return $this->phone ? str_repeat('*', max(0, strlen($this->phone) - 3)) . substr($this->phone, -3) : '';
    }

    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subMonthsNoOverflow(self::KEEP_MONTHS));
    }
}
