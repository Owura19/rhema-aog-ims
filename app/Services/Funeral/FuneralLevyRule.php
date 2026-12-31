<?php

namespace App\Services\Funeral;

use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * The one rule for "does this membership owe this event's levy". FuneralStanding (to spot a missing
 * liability row) and the backfill command (to write the rows) both ask here, so they cannot disagree.
 *
 * Owed when ALL of these hold:
 *  - the event has a date (date_recorded);
 *  - the membership has a valid dues_start (YYYY-MM) that is on or before the event's month;
 *  - it had not withdrawn before the event's date (a withdrawal on or after that date still owes);
 *  - it is not "inactive with no withdrawal date" (nobody can say when it left, so it is reported, not charged).
 *
 * dues_start, not enrolled_date, is the membership start: in the imported records every enrolled_date
 * is the date the person was typed into the old system, after the levies they paid.
 * Pure: no database, no clock.
 */
class FuneralLevyRule
{
    public const OWES = 'owes';

    public const NO_EVENT_DATE = 'no_event_date';

    public const NO_START = 'no_start';

    public const STARTS_AFTER = 'starts_after';

    public const WITHDRAWN_BEFORE = 'withdrawn_before';

    public const INACTIVE_UNDATED = 'inactive_undated';

    /** One of the constants above: OWES, or the reason the membership does not owe this event. */
    public function decide(?string $duesStart, CarbonInterface|string|null $withdrawalDate, bool $isActive, CarbonInterface|string|null $eventDate): string
    {
        $event = $this->day($eventDate);
        if ($event === null) {
            return self::NO_EVENT_DATE;
        }
        if (! self::validMonth($duesStart)) {
            return self::NO_START;
        }
        if ($duesStart > substr($event, 0, 7)) {
            return self::STARTS_AFTER;
        }
        $withdrawn = $this->day($withdrawalDate);
        if ($withdrawn !== null && $withdrawn < $event) {
            return self::WITHDRAWN_BEFORE;
        }
        if ($withdrawn === null && ! $isActive) {
            return self::INACTIVE_UNDATED;
        }

        return self::OWES;
    }

    public function owes(?string $duesStart, CarbonInterface|string|null $withdrawalDate, bool $isActive, CarbonInterface|string|null $eventDate): bool
    {
        return $this->decide($duesStart, $withdrawalDate, $isActive, $eventDate) === self::OWES;
    }

    /** A usable dues_start: YYYY-MM with a month from 01 to 12. */
    public static function validMonth(?string $value): bool
    {
        return $value !== null && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $value) === 1;
    }

    private function day(CarbonInterface|string|null $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return ($value instanceof CarbonInterface ? $value : Carbon::parse($value))->toDateString();
    }
}
