<?php

namespace App\Services\Funeral;

use App\Models\FuneralChange;
use App\Models\FuneralMembership;
use App\Models\Member;
use App\Models\MemberChange;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The one place a funeral membership is linked to, or unlinked from, a Rhema member. The importer, the
 * artisan command and the screen all come through here, so every link leaves the same audit rows:
 * one in funeral_changes and one in the member's own change history. No names go into either.
 */
class FuneralLinker
{
    public const MEMBER_FIELD = 'funeral_membership';

    /** @throws InvalidArgumentException when the link is not allowed */
    public function link(int $membershipId, int $memberId, ?User $by = null, string $source = 'link'): FuneralMembership
    {
        return DB::transaction(function () use ($membershipId, $memberId, $by, $source) {
            $membership = FuneralMembership::lockForUpdate()->find($membershipId)
                ?? throw new InvalidArgumentException('That funeral membership does not exist.');
            $member = Member::find($memberId)   // soft-deleted members are not found
                ?? throw new InvalidArgumentException('That Rhema member does not exist or has been deleted.');

            if ($membership->member_id !== null) {
                throw new InvalidArgumentException(
                    $membership->member_id === $member->id
                        ? 'That funeral membership is already linked to this member.'
                        : 'That funeral membership is already linked to another member. Unlink it first.'
                );
            }

            $membership->forceFill(['member_id' => $member->id, 'linked_at' => now(), 'linked_by' => $by?->id])->save();
            $this->audit($membership, $member->id, $by, $source, null, 'Linked to '.$member->member_id);
            $this->memberAudit($member->id, $by, null, 'Funeral member no. '.$membership->funeral_member_no.' linked');

            return $membership;
        });
    }

    /** @throws InvalidArgumentException */
    public function unlink(int $membershipId, User $by, string $note): FuneralMembership
    {
        $note = trim($note);
        if ($note === '') {
            throw new InvalidArgumentException('A note is needed to unlink.');
        }

        return DB::transaction(function () use ($membershipId, $by, $note) {
            $membership = FuneralMembership::lockForUpdate()->find($membershipId)
                ?? throw new InvalidArgumentException('That funeral membership does not exist.');
            if ($membership->member_id === null) {
                throw new InvalidArgumentException('That funeral membership is not linked.');
            }
            $memberId = $membership->member_id;
            $previous = Member::withTrashed()->whereKey($memberId)->value('member_id') ?? "#{$memberId}";

            $membership->forceFill(['member_id' => null, 'linked_at' => null, 'linked_by' => null])->save();
            $this->audit($membership, $memberId, $by, 'unlink', 'Linked to '.$previous, 'Unlinked: '.$note);
            $this->memberAudit($memberId, $by, 'Funeral member no. '.$membership->funeral_member_no.' linked', 'Funeral member no. '.$membership->funeral_member_no.' unlinked');

            return $membership;
        });
    }

    /** Other funeral memberships already linked to this Rhema member (for the "already has one" warning). */
    public function othersLinkedTo(int $memberId, ?int $exceptMembershipId = null): int
    {
        return FuneralMembership::where('member_id', $memberId)
            ->when($exceptMembershipId, fn ($q) => $q->where('id', '!=', $exceptMembershipId))
            ->count();
    }

    private function audit(FuneralMembership $membership, int $memberId, ?User $by, string $source, ?string $old, string $new): void
    {
        FuneralChange::create([
            'funeral_membership_id' => $membership->id, 'member_id' => $memberId,
            'user_id' => $by?->id, 'user_name' => $by?->name, 'source' => $source,
            'field' => 'member_link', 'old_value' => $old, 'new_value' => $new,
        ]);
    }

    private function memberAudit(int $memberId, ?User $by, ?string $old, string $new): void
    {
        MemberChange::create([
            'member_id' => $memberId, 'user_id' => $by?->id, 'user_name' => $by?->name, 'source' => 'funeral',
            'field' => self::MEMBER_FIELD, 'old_value' => $old, 'new_value' => $new,
        ]);
    }
}
