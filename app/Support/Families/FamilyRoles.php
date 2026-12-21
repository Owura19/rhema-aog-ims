<?php

namespace App\Support\Families;

use App\Models\Family;
use App\Models\Member;
use Illuminate\Validation\ValidationException;

/** The roles a member can have in a family, and the one-Head-per-family rule. */
final class FamilyRoles
{
    public const ALL = ['Head', 'Spouse', 'Child', 'Other'];

    /** The roles to offer: the four, plus a stored odd value so that opening the page does not silently clear it. */
    public static function options(?string $stored): array
    {
        return filled($stored) && ! in_array($stored, self::ALL, true) ? [...self::ALL, $stored] : self::ALL;
    }

    /**
     * Refuses to make a second Head. Only a save that changes the family or the role is checked, so a family
     * that already has two Heads from old data can still have other details of its members saved.
     * Call it inside the saving transaction: it locks the family so two saves cannot both become Head.
     */
    public static function ensureSingleHead(?Member $member, ?int $familyId, ?string $role): void
    {
        if (! $familyId || $role !== 'Head') {
            return;
        }
        if ($member && (int) $member->family_id === $familyId && $member->family_role === 'Head') {
            return;   // already the Head: nothing is changing
        }

        $family = Family::whereKey($familyId)->lockForUpdate()->first();
        $other = Member::where('family_id', $familyId)->where('family_role', 'Head')
            ->when($member, fn ($query) => $query->whereKeyNot($member->id))->first();

        if ($other) {
            throw ValidationException::withMessages(['family_role' => "{$other->full_name} is already the Head of "
                . ($family?->family_name ?? 'this family') . '. A family can have only one Head: change their role first, or pick another role here.']);
        }
    }
}
