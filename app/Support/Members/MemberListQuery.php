<?php

namespace App\Support\Members;

use App\Models\Member;
use Illuminate\Database\Eloquent\Builder;

/** The member list's search and filters, also used to queue members on "Complete profile". */
final class MemberListQuery
{
    public const PARAMS = ['search', 'status', 'gender', 'member_type', 'missing'];

    /** Search, gender and member type; status and "Missing" are applied separately. */
    public static function filtered(array $filters): Builder
    {
        $query = Member::query();

        if (($filters['search'] ?? '') !== '') {
            self::search($query, $filters['search']);
        }
        foreach (['gender', 'member_type'] as $column) {
            if (($filters[$column] ?? '') !== '') {
                $query->where($column, $filters[$column]);
            }
        }

        return $query;
    }

    /** '' and 'all' mean every status. */
    public static function withStatus(Builder $query, string $status): Builder
    {
        return $status === '' || $status === 'all' ? $query : $query->where('membership_status', $status);
    }

    /**
     * Name, member ID, envelope number, email or phone. A full name matches when every word
     * is in one of the name fields; a phone matches however it was spaced.
     */
    public static function search(Builder $query, string $search): void
    {
        $words = preg_split('/\s+/', trim($search), -1, PREG_SPLIT_NO_EMPTY);
        $digits = preg_match('/^\+?[\d\s\-]+$/', trim($search)) ? preg_replace('/[\s\-]/', '', $search) : '';

        $query->where(function (Builder $q) use ($search, $words, $digits) {
            foreach (['first_name', 'last_name', 'other_name', 'member_id', 'envelope_number', 'email', 'phone'] as $column) {
                $q->orWhere($column, 'like', "%{$search}%");
            }

            if (count($words) > 1) {
                $q->orWhere(function (Builder $name) use ($words) {
                    foreach ($words as $word) {
                        $name->where(function (Builder $any) use ($word) {
                            $any->where('first_name', 'like', "%{$word}%")
                                ->orWhere('last_name', 'like', "%{$word}%")
                                ->orWhere('other_name', 'like', "%{$word}%");
                        });
                    }
                });
            }

            if (strlen($digits) >= 3) {
                foreach (['phone', 'alt_phone'] as $column) {
                    $q->orWhereRaw("REPLACE(REPLACE({$column}, ' ', ''), '-', '') LIKE ?", ["%{$digits}%"]);
                }
            }
        });
    }
}
