<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One family created, renamed or deleted (see App\Support\Families\FamilyAudit). Never edited once written. */
class FamilyChange extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['family_id', 'family_name', 'user_id', 'user_name', 'action', 'old_value', 'new_value'];

    protected $casts = ['created_at' => 'datetime'];
}
