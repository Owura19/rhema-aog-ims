<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Audit row: what happened to a payroll run, who did it and why (created, regenerated, excluded, included, finalised, reopened). */
class PayrollRunEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['run_id', 'action', 'payroll_staff_id', 'user_id', 'note'];

    public function run()
    {
        return $this->belongsTo(PayrollRun::class, 'run_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function staff()
    {
        return $this->belongsTo(PayrollStaff::class, 'payroll_staff_id');
    }
}
