<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One month's staff payroll: draft until finalised, then locked (only a Super Admin can reopen it). */
class PayrollRun extends Model
{
    public const DRAFT = 'draft';

    public const FINALISED = 'finalised';

    protected $fillable = [
        'period', 'status', 'rates_snapshot', 'total_basic', 'total_ssnit_employee', 'total_ssnit_employer',
        'total_paye', 'total_net', 'created_by', 'finalised_by', 'finalised_at',
    ];

    protected $casts = [
        'rates_snapshot' => 'array',
        'total_basic' => 'decimal:2',
        'total_ssnit_employee' => 'decimal:2',
        'total_ssnit_employer' => 'decimal:2',
        'total_paye' => 'decimal:2',
        'total_net' => 'decimal:2',
        'finalised_at' => 'datetime',
    ];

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
        return $this->hasMany(PayrollRunLine::class, 'run_id')->orderBy('full_name');
    }

    /** Lines that are paid (not excluded). */
    public function paidLines()
    {
        return $this->lines()->whereNull('excluded_at');
    }

    public function events()
    {
        return $this->hasMany(PayrollRunEvent::class, 'run_id')->orderBy('id');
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
