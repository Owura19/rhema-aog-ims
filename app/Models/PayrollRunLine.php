<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One person's pay for one run, with their details copied as they were. Account/SSNIT/TIN are encrypted. */
class PayrollRunLine extends Model
{
    protected $fillable = [
        'run_id', 'payroll_staff_id', 'full_name', 'job_title', 'category', 'bank_name', 'bank_account_no', 'ssnit_no', 'tin',
        'basic', 'ssnit_base', 'ssnit_employee', 'ssnit_employer', 'tier1', 'tier2', 'taxable', 'paye', 'net',
        'excluded_at', 'excluded_note',
    ];

    protected $casts = [
        'bank_account_no' => 'encrypted',
        'ssnit_no' => 'encrypted',
        'tin' => 'encrypted',
        'basic' => 'decimal:2', 'ssnit_base' => 'decimal:2', 'ssnit_employee' => 'decimal:2', 'ssnit_employer' => 'decimal:2',
        'tier1' => 'decimal:2', 'tier2' => 'decimal:2', 'taxable' => 'decimal:2', 'paye' => 'decimal:2', 'net' => 'decimal:2',
        'excluded_at' => 'datetime',
    ];

    public function run()
    {
        return $this->belongsTo(PayrollRun::class, 'run_id');
    }

    public function staff()
    {
        return $this->belongsTo(PayrollStaff::class, 'payroll_staff_id');
    }

    public function isExcluded(): bool
    {
        return $this->excluded_at !== null;
    }
}
