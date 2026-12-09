<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** SSNIT rates and insurable-earnings limits in force from a date. Percentages are stored like 5.5000 = 5.5%. */
class PayrollRateSet extends Model
{
    protected $fillable = [
        'effective_from', 'ssnit_employee_pct', 'ssnit_employer_pct', 'tier1_pct', 'tier2_pct',
        'ssnit_min_insurable', 'ssnit_max_insurable', 'note', 'created_by',
    ];

    protected $casts = [
        'effective_from' => 'date',
        'ssnit_employee_pct' => 'decimal:4',
        'ssnit_employer_pct' => 'decimal:4',
        'tier1_pct' => 'decimal:4',
        'tier2_pct' => 'decimal:4',
        'ssnit_min_insurable' => 'decimal:2',
        'ssnit_max_insurable' => 'decimal:2',
    ];
}
