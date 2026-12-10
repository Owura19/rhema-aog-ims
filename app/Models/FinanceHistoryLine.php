<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** One historical figure: a line (or a sub-line of it) for a month, in pesewas. Never edited or deleted. */
class FinanceHistoryLine extends Model
{
    protected $guarded = [];

    protected $casts = ['amount_pesewas' => 'integer'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('History figures are read-only: import a replacement instead.'));
        static::deleting(fn () => throw new LogicException('History figures are read-only: import a replacement instead.'));
    }

    public function import(): BelongsTo
    {
        return $this->belongsTo(FinanceHistoryImport::class, 'import_id');
    }
}
