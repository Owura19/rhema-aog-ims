<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class NonStaffRunLine extends Model
{
    protected $fillable = ['run_id', 'recipient_id', 'name', 'role_description', 'bank_name', 'bank_account_no', 'amount', 'excluded_at', 'excluded_note'];

    protected $casts = ['bank_account_no' => 'encrypted', 'amount' => 'decimal:2', 'excluded_at' => 'datetime'];

    public function run()
    {
        return $this->belongsTo(NonStaffRun::class, 'run_id');
    }

    public function isExcluded(): bool
    {
        return $this->excluded_at !== null;
    }
}
