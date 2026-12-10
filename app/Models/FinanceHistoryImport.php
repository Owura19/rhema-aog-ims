<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One import of historical figures (see FinanceHistoryImporter). Read-only history: only the
 * importer creates these, and replacing one marks it superseded instead of deleting it.
 */
class FinanceHistoryImport extends Model
{
    public const ACTIVE = 'active';
    public const SUPERSEDED = 'superseded';

    protected $guarded = [];

    protected $casts = [
        'imported_at'   => 'datetime',
        'superseded_at' => 'datetime',
    ];

    public function lines(): HasMany
    {
        return $this->hasMany(FinanceHistoryLine::class, 'import_id');
    }

    public function importer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'imported_by');
    }

    public function scopeActive($query)
    {
        return $query->where('status', self::ACTIVE);
    }
}
