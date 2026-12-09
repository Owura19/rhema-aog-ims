<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One month's non-staff allowance voucher list: draft until finalised, then locked. */
class NonStaffRun extends Model
{
    public const DRAFT = 'draft';

    public const FINALISED = 'finalised';

    protected $fillable = ['period', 'status', 'total', 'created_by', 'finalised_by', 'finalised_at'];

    protected $casts = ['total' => 'decimal:2', 'finalised_at' => 'datetime'];

    public function isDraft(): bool
    {
        return $this->status === self::DRAFT;
    }

    public function isFinalised(): bool
    {
        return $this->status === self::FINALISED;
    }

    public function monthLabel(): string
    {
        return date('F Y', strtotime($this->period . '-01'));
    }

    public function lines()
    {
        return $this->hasMany(NonStaffRunLine::class, 'run_id')->orderBy('name');
    }

    public function paidLines()
    {
        return $this->lines()->whereNull('excluded_at');
    }

    public function events()
    {
        return $this->hasMany(NonStaffRunEvent::class, 'run_id')->orderBy('id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function finaliser()
    {
        return $this->belongsTo(User::class, 'finalised_by');
    }
}
