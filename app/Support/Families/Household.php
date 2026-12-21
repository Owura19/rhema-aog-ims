<?php

namespace App\Support\Families;

use App\Models\Family;
use App\Models\Member;
use Illuminate\Support\Collection;

/** A family laid out as a household: head, spouse, children, others. Under-18s are shown by name only. */
final class Household
{
    public const ADULT_AGE = 18;

    /** Under 18 from the date of birth; with no date of birth, a member whose role is Child counts as under 18. */
    public static function isUnder18(Member $member): bool
    {
        if ($member->date_of_birth) {
            return $member->date_of_birth->age < self::ADULT_AGE;
        }

        return $member->family_role === 'Child';
    }

    /** @return array{Head: Collection, Spouse: Collection, Child: Collection, Other: Collection} */
    public static function groups(Family $family): array
    {
        $members = $family->members()
            ->select(['id', 'family_id', 'first_name', 'other_name', 'last_name', 'photo', 'date_of_birth', 'family_role'])
            ->orderBy('first_name')->orderBy('last_name')->get();

        $groups = ['Head' => collect(), 'Spouse' => collect(), 'Child' => collect(), 'Other' => collect()];
        foreach ($members as $member) {
            $groups[in_array($member->family_role, ['Head', 'Spouse', 'Child'], true) ? $member->family_role : 'Other']->push($member);
        }

        return $groups;
    }
}
