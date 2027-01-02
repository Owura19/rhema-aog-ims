<?php

namespace App\Services\Funeral;

use App\Models\FuneralChange;
use App\Models\FuneralMembership;
use App\Models\Member;
use App\Models\MemberChange;
use App\Models\User;
use App\Services\Harvest\NameMatcher;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Enrols a church member who has no funeral record (Stage 3b). One transaction:
 *  1. lock the member row, so two enrolments of the same person queue up and the second finds the first;
 *  2. refuse a deceased or deleted member, one who already has a funeral record, and a possible duplicate
 *     (an UNLINKED funeral record with the same name) unless the enroller ticked "this is a different person";
 *  3. read the highest funeral number under a lock and give the next one (a clash on the unique number is retried);
 *  4. write the membership (linked, active, dues from the chosen month), the funeral audit row and the member's own history line.
 * No levy is added here: the caller sends the enroller to the levy preview when an earlier start month would owe some.
 * The audit text holds the funeral number and the start month only: no name, no phone.
 */
class FuneralEnrolment
{
    private const ATTEMPTS = 5;

    /**
     * Unlinked funeral records whose name matches this church member (the same matcher the Funeral page's link suggestions use).
     *
     * @return list<array{id: int, no: int, name: string}>
     */
    public function possibleDuplicates(Member $member): array
    {
        $out = [];
        foreach (DB::table('funeral_memberships')->whereNull('member_id')->orderBy('funeral_member_no')->get(['id', 'funeral_member_no', 'full_name']) as $row) {
            if (NameMatcher::matchesMember($member, $row->full_name)) {
                $out[] = ['id' => (int) $row->id, 'no' => (int) $row->funeral_member_no, 'name' => (string) $row->full_name];
            }
        }

        return array_slice($out, 0, 5);
    }

    /** The number the next enrolment would get, for display only (the real one is read under a lock). */
    public function nextNumber(): int
    {
        return (int) DB::table('funeral_memberships')->max('funeral_member_no') + 1;
    }

    /** @throws InvalidArgumentException when the enrolment is not allowed */
    public function enrol(int $memberId, string $startMonth, bool $differentPerson, User $by): FuneralMembership
    {
        (new FuneralMembershipActions)->checkStart($startMonth);

        for ($attempt = 1; ; $attempt++) {
            try {
                return DB::transaction(fn () => $this->write($memberId, $startMonth, $differentPerson, $by));
            } catch (QueryException $e) {
                $code = $e->errorInfo[1] ?? null;
                $numberClash = $code === 1062 && str_contains($e->getMessage(), 'funeral_member_no');
                if ($attempt < self::ATTEMPTS && ($numberClash || in_array($code, [1213, 1205], true))) {
                    continue;            // someone took the number, or the database asked us to try again
                }

                throw $e;
            }
        }
    }

    private function write(int $memberId, string $startMonth, bool $differentPerson, User $by): FuneralMembership
    {
        $member = Member::lockForUpdate()->find($memberId)     // soft-deleted members are not found
            ?? throw new InvalidArgumentException('That church member was not found.');
        if ($member->membership_status === 'Deceased') {
            throw new InvalidArgumentException('This member is marked Deceased and cannot be enrolled.');
        }
        if (($existing = DB::table('funeral_memberships')->where('member_id', $member->id)->value('funeral_member_no')) !== null) {
            throw new InvalidArgumentException('This member already has funeral member no. '.$existing.'.');
        }
        if (! $differentPerson && $this->possibleDuplicates($member) !== []) {
            throw new InvalidArgumentException('There may already be a funeral record for this person that is not linked. Check it, then tick "I have checked: this is a different person" to enrol anyway.');
        }

        $number = (int) DB::table('funeral_memberships')->lockForUpdate()->max('funeral_member_no') + 1;

        $membership = (new FuneralMembership)->forceFill([
            'funeral_member_no' => $number, 'member_id' => $member->id, 'linked_at' => now(), 'linked_by' => $by->id,
            'full_name' => trim($member->first_name.' '.$member->last_name), 'enrolled_date' => now()->toDateString(),
            'is_active' => true, 'dues_start' => $startMonth,
        ]);
        $membership->save();

        FuneralChange::create([
            'funeral_membership_id' => $membership->id, 'member_id' => $member->id, 'user_id' => $by->id, 'user_name' => $by->name,
            'source' => 'enrol', 'field' => 'enrolment', 'old_value' => null,
            'new_value' => 'Enrolled as funeral member no. '.$number.', dues from '.$startMonth,
        ]);
        MemberChange::create([
            'member_id' => $member->id, 'user_id' => $by->id, 'user_name' => $by->name, 'source' => 'funeral',
            'field' => FuneralLinker::MEMBER_FIELD, 'old_value' => null, 'new_value' => 'Funeral member no. '.$number.' enrolled',
        ]);

        return $membership;
    }
}
