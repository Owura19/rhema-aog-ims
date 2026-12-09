<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A person on the church payroll. Not linked to member records. Bank, SSNIT and TIN numbers are encrypted at rest. */
class PayrollStaff extends Model
{
    protected $table = 'payroll_staff';

    public const CATEGORIES = ['Pastors', 'Office and admin staff', 'Other church workers'];

    protected $fillable = [
        'full_name', 'job_title', 'category', 'basic_salary', 'bank_name', 'bank_account_no',
        'ssnit_no', 'tin', 'is_active', 'start_date', 'end_date',
    ];

    protected $casts = [
        'basic_salary' => 'decimal:2',
        'bank_account_no' => 'encrypted',
        'ssnit_no' => 'encrypted',
        'tin' => 'encrypted',
        'is_active' => 'boolean',
        'start_date' => 'date',
        'end_date' => 'date',
    ];

    /**
     * Who a run for $period (YYYY-MM) pays: active, started on or before the end of that month, and not
     * ended before that month began. A full month's salary, never prorated.
     */
    public function scopePayableIn($query, string $period)
    {
        $first = $period . '-01';
        $last = date('Y-m-t', strtotime($first));

        return $query->where('is_active', true)
            ->whereDate('start_date', '<=', $last)
            ->where(fn ($q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', $first));
    }
}
