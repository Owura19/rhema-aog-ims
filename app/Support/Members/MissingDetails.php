<?php

namespace App\Support\Members;

use Illuminate\Database\Eloquent\Builder;

/** The details a member record can be missing, for the "Missing" filter on the member list. */
final class MissingDetails
{
    /** key => [label, the SQL that is true when it is missing]. Fixed strings: nothing from the request. */
    public const CHECKS = [
        'photo'             => ['Photo', "COALESCE(photo, '') = ''"],
        'phone'             => ['Phone', "TRIM(COALESCE(phone, '')) = ''"],
        'date_of_birth'     => ['Date of birth', 'date_of_birth IS NULL'],
        // Either address will do.
        'address'           => ['Address', "(TRIM(COALESCE(residential_address, '')) = '' AND TRIM(COALESCE(digital_address, '')) = '')"],
        'occupation'        => ['Occupation', "TRIM(COALESCE(occupation, '')) = ''"],
        // A contact needs both a name and a number to be of use.
        'emergency_contact' => ['Emergency contact', "(TRIM(COALESCE(emergency_contact_name, '')) = '' OR TRIM(COALESCE(emergency_contact_phone, '')) = '')"],
        'date_joined'       => ['Date joined', 'date_joined IS NULL'],
        'date_baptized'     => ['Date baptised', 'date_baptized IS NULL'],
        'envelope_number'   => ['Envelope number', "TRIM(COALESCE(envelope_number, '')) = ''"],
    ];

    public static function filter(Builder $query, string $key): Builder
    {
        return $query->whereRaw(self::CHECKS[$key][1]);
    }

    /** @return array<string, int> how many of the query's members miss each detail, from one query */
    public static function counts(Builder $query): array
    {
        $columns = [];
        foreach (self::CHECKS as $key => [, $sql]) {
            $columns[] = "SUM(CASE WHEN {$sql} THEN 1 ELSE 0 END) AS {$key}";
        }
        $row = $query->toBase()->selectRaw(implode(', ', $columns))->first();

        return array_map(fn (string $key) => (int) ($row->{$key} ?? 0), array_combine(array_keys(self::CHECKS), array_keys(self::CHECKS)));
    }
}
