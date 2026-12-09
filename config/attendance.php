<?php

/*
|--------------------------------------------------------------------------
| Attendance reports (App\Services\Attendance\AttendanceReports)
|--------------------------------------------------------------------------
| Every rule of the four reports (weekly summary, trend, absentee follow-up, member
| record) is read from here, so changing one is a one-line edit. After editing this
| file on the server run `php artisan optimize` (config is cached in production).
|
| A "tracked Sunday" is a Sunday (a service dated that day, not Cancelled, not in the
| future) with at least one COUNTED attendance record.
*/

return [

    /* Only these statuses count as having attended. Absent and Excused never do. */
    'counted_statuses' => ['Present', 'Late'],

    /*
     * The slots of a normal and a Joint Sunday. A service is placed in a slot by its name,
     * then by its start time, against the programme of config/church_programs.php with the
     * same key (`name` and `start` here stand in while that programme is not in the file).
     * `words` also catch hand-made names such as "2nd Service". Any service that fits no
     * slot is listed under "Other services".
     */
    'slots' => [
        'first'  => ['label' => 'First Service',  'program' => 'sunday-first-service',  'name' => 'Sunday First Service',  'start' => '07:00', 'words' => ['first', '1st']],
        'second' => ['label' => 'Second Service', 'program' => 'sunday-second-service', 'name' => 'Sunday Second Service', 'start' => '09:30', 'words' => ['second', '2nd']],
        'joint'  => ['label' => 'Joint Service',  'program' => 'joint-service',         'name' => 'Joint Service',         'start' => '09:00', 'words' => ['joint']],
    ],

    /* How many Sundays the weekly summary and the trend offer (the first is the default). */
    'weeks' => [8, 4, 12, 26, 52],

    /*
     * Member record statuses, checked in this order: New, Lapsed, Regular, Irregular,
     * No record.
     *
     *  new_within     New: first attendance, or date_joined, falls within the last this-many
     *                 tracked Sundays.
     *  lapsed_after   Lapsed: attended before, but none of the last this-many tracked Sundays.
     *  regular_percent / min_eligible
     *                 Regular: attended at least this % of the member's eligible tracked
     *                 Sundays, with at least this many eligible. Eligible = tracked Sundays
     *                 from the member's date_joined (or first attendance, if earlier).
     *  Irregular      attended at least once, but below that.
     *  No record      no attendance at all.
     *
     *  window         null counts every tracked Sunday; a number counts only the latest
     *                 this-many tracked Sundays for Regular / Irregular.
     */
    'member' => [
        'new_within'      => 4,
        'lapsed_after'    => 3,
        'regular_percent' => 75,
        'min_eligible'    => 2,
        'window'          => null,
    ],

    /* The absentee list's second view: missed at least this many tracked Sundays in a row. */
    'missed_in_a_row' => 2,
];
