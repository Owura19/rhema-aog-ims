<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One changed field on a member (see App\Support\Members\MemberAudit). Never edited once written. */
class MemberChange extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['member_id', 'user_id', 'user_name', 'source', 'field', 'old_value', 'new_value'];

    protected $casts = ['created_at' => 'datetime'];
}
