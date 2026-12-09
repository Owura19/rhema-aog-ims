<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A person paid a fixed monthly allowance outside payroll. Need not be a member. Account number is encrypted. */
class NonStaffRecipient extends Model
{
    protected $fillable = ['name', 'role_description', 'bank_name', 'bank_account_no', 'monthly_allowance', 'is_active'];

    protected $casts = [
        'bank_account_no' => 'encrypted',
        'monthly_allowance' => 'decimal:2',
        'is_active' => 'boolean',
    ];
}
