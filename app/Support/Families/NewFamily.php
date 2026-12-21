<?php

namespace App\Support\Families;

use App\Models\Family;

/** Creates the family typed into a "New family" box. Call it inside the same transaction as the member's save. */
final class NewFamily
{
    /** The tidied name typed into the box, or '' when it is empty. Validation has already passed. */
    public static function name(?string $typed): string
    {
        return FamilyNames::clean((string) $typed);
    }

    public static function create(string $name): Family
    {
        $family = Family::create(['family_name' => $name, 'created_by' => auth()->id()]);
        FamilyAudit::created($family);

        return $family;
    }
}
