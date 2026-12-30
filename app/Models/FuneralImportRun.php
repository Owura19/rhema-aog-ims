<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A record of one funeral:import run, with its reconciliation totals. */
class FuneralImportRun extends Model
{
    public $timestamps = false;

    protected $fillable = ['batch', 'dry_run', 'status', 'totals', 'user_id', 'started_at', 'finished_at'];

    protected $casts = ['dry_run' => 'boolean', 'totals' => 'array', 'started_at' => 'datetime', 'finished_at' => 'datetime'];
}
