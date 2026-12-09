<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Audit row for a non-staff run: created, regenerated, excluded, included, finalised, reopened. */
class NonStaffRunEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['run_id', 'action', 'recipient_id', 'user_id', 'note'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function recipient()
    {
        return $this->belongsTo(NonStaffRecipient::class, 'recipient_id');
    }
}
