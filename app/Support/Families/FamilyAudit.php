<?php

namespace App\Support\Families;

use App\Models\Family;
use App\Models\FamilyChange;
use App\Models\Member;
use App\Models\MemberChange;
use App\Models\MemberRelationship;

/** The change-history rows for families and for the relationships between members. */
final class FamilyAudit
{
    public const SOURCE = 'relationships';

    public static function created(Family $family): void
    {
        self::family($family, 'created', null, $family->family_name);
    }

    public static function renamed(Family $family, string $oldName): void
    {
        self::family($family, 'renamed', $oldName, $family->family_name);
    }

    public static function deleted(Family $family): void
    {
        self::family($family, 'deleted', $family->family_name, null);
    }

    /** One row on each member's own history, worded from that member's side. */
    public static function relationshipAdded(Member $member, Member $related, string $type): void
    {
        self::relationship($member, $related, $type, added: true);
    }

    public static function relationshipRemoved(Member $member, Member $related, string $type): void
    {
        self::relationship($member, $related, $type, added: false);
    }

    private static function family(Family $family, string $action, ?string $old, ?string $new): void
    {
        $user = auth()->user();

        FamilyChange::create([
            'family_id'   => $family->id,
            'family_name' => $family->family_name,
            'user_id'     => $user?->id,
            'user_name'   => $user?->name,
            'action'      => $action,
            'old_value'   => $old,
            'new_value'   => $new,
        ]);
    }

    private static function relationship(Member $member, Member $related, string $type, bool $added): void
    {
        $user = auth()->user();
        $inverse = MemberRelationship::inverseType($type);

        // $type is what $related is to $member; the other member sees the inverse.
        foreach ([[$member, $related, $type], [$related, $member, $inverse]] as [$subject, $other, $kind]) {
            $text = "{$other->full_name} (" . ucfirst($kind) . ')';
            MemberChange::create([
                'member_id' => $subject->id,
                'user_id'   => $user?->id,
                'user_name' => $user?->name,
                'source'    => self::SOURCE,
                'field'     => 'relationship',
                'old_value' => $added ? null : $text,
                'new_value' => $added ? $text : null,
            ]);
        }
    }
}
