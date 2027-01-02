<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One audit row for a funeral membership (import, link, unlink, edit). Never edited once written. */
class FuneralChange extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['funeral_membership_id', 'member_id', 'user_id', 'user_name', 'source', 'field', 'old_value', 'new_value', 'reason', 'funeral_receipt_id'];

    protected $casts = ['created_at' => 'datetime'];
}
