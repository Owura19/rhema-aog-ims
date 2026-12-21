<?php

namespace App\Support\Families;

use App\Models\Family;

/** Family names: tidied, and checked for look-alikes. A look-alike is a warning, never a block. */
final class FamilyNames
{
    /** Trimmed, with runs of spaces made single. */
    public static function clean(string $name): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $name));
    }

    /** Another family with the same name, ignoring capitals and spacing. */
    public static function lookAlike(string $name, ?int $exceptId = null): ?Family
    {
        return Family::query()
            ->whereRaw('LOWER(family_name) = ?', [mb_strtolower(self::clean($name))])
            ->when($exceptId, fn ($query) => $query->whereKeyNot($exceptId))
            ->orderBy('id')
            ->first();
    }

    public static function warning(string $name, Family $other): string
    {
        $count = $other->members()->count();

        return "A family called “{$other->family_name}” already exists ({$count} " . ($count === 1 ? 'member' : 'members')
            . '). Pick that one instead, or tick “Create it anyway” if this is a different family.';
    }
}
