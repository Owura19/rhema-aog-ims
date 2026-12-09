<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Key/value payroll settings. Today: 'start_month' (YYYY-MM), no run before it. */
class PayrollSetting extends Model
{
    public const START_MONTH = 'start_month';

    public const DEFAULT_START_MONTH = '2027-01';

    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['key', 'value'];

    public static function startMonth(): string
    {
        return static::where('key', self::START_MONTH)->value('value') ?? self::DEFAULT_START_MONTH;
    }

    public static function setStartMonth(string $period): void
    {
        static::updateOrCreate(['key' => self::START_MONTH], ['value' => $period]);
    }
}
