<?php

namespace App\Services\Funeral;

use App\Models\FuneralChange;
use App\Models\FuneralMembership;
use App\Models\MemberChange;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Withdraw, reinstate and set the dues start month of a funeral membership. One transaction each, the membership row
 * locked, and every change leaves a funeral_changes row (who, when, old, new, reason; source withdraw / reinstate /
 * start) plus a line in the church member's own history when the membership is linked. No name or phone goes into either.
 *
 * It never touches funeral_levy_liabilities: changing a start month or a withdrawal date changes what the levy rule
 * says, not the rows already written. Missing rows are added afterwards, on confirmation, by FuneralLiabilityBackfill.
 */
class FuneralMembershipActions
{
    public const EARLIEST_START = '2000-01';

    public const MAX_REASON = 500;

    public const NOT_ACTIVE_UNDATED = 'Not active, no date of leaving';

    /** The last start month that can be set: 12 months after the current month. */
    public static function latestStart(): string
    {
        return Carbon::today()->startOfMonth()->addMonthsNoOverflow(12)->format('Y-m');
    }

    /** @throws InvalidArgumentException */
    public function withdraw(int $membershipId, string $date, string $reason, User $by): FuneralMembership
    {
        $reason = $this->reason($reason);
        $day = $this->day($date);

        return DB::transaction(function () use ($membershipId, $day, $reason, $by) {
            $m = $this->lock($membershipId);
            if ($m->withdrawal_date !== null) {
                throw new InvalidArgumentException('This member has already withdrawn. Reinstate them first if that was a mistake.');
            }
            if ($day->gt(Carbon::today())) {
                throw new InvalidArgumentException('The date left cannot be in the future.');
            }
            if (FuneralLevyRule::validMonth($m->dues_start) && $day->format('Y-m') < $m->dues_start) {
                throw new InvalidArgumentException('The date left cannot be before the dues start month ('.$m->dues_start.').');
            }

            $old = $this->state($m);
            $m->forceFill(['is_active' => false, 'withdrawal_date' => $day->toDateString(), 'withdrawal_reason' => $reason, 'withdrawn_by' => $by->id])->save();
            $this->audit($m, $by, 'withdraw', 'withdrawal', $old, 'Withdrawn '.$day->toDateString(), $reason);
            $this->memberAudit($m, $by, 'Funeral member no. '.$m->funeral_member_no.' withdrawn');

            return $m;
        });
    }

    /**
     * @param  string|null  $startMonth  a new dues start month, or null to keep the one on record
     *
     * @throws InvalidArgumentException
     */
    public function reinstate(int $membershipId, ?string $startMonth, string $reason, User $by): FuneralMembership
    {
        $reason = $this->reason($reason);
        if ($startMonth !== null) {
            $this->checkStart($startMonth);
        }

        return DB::transaction(function () use ($membershipId, $startMonth, $reason, $by) {
            $m = $this->lock($membershipId);
            if ($m->is_active && $m->withdrawal_date === null) {
                throw new InvalidArgumentException('This member is already active.');
            }
            if ($startMonth === null && ! FuneralLevyRule::validMonth($m->dues_start)) {
                throw new InvalidArgumentException('A dues start month is needed: there is none on record to keep.');
            }

            $old = $this->state($m);
            $oldStart = $m->dues_start;
            $m->forceFill(['is_active' => true, 'withdrawal_date' => null, 'withdrawal_reason' => null, 'withdrawn_by' => null]);
            if ($startMonth !== null) {
                $m->forceFill(['dues_start' => $startMonth]);
            }
            $m->save();

            $this->audit($m, $by, 'reinstate', 'withdrawal', $old, 'Reinstated', $reason);
            if ($startMonth !== null && $startMonth !== $oldStart) {
                $this->audit($m, $by, 'reinstate', 'dues_start', $oldStart, $startMonth, $reason);
            }
            $this->memberAudit($m, $by, 'Funeral member no. '.$m->funeral_member_no.' reinstated');

            return $m;
        });
    }

    /** @throws InvalidArgumentException */
    public function setStart(int $membershipId, string $month, string $reason, User $by): FuneralMembership
    {
        $this->checkStart($month);
        $reason = $this->reason($reason);

        return DB::transaction(function () use ($membershipId, $month, $reason, $by) {
            $m = $this->lock($membershipId);
            if ($m->dues_start === $month) {
                throw new InvalidArgumentException('That is already the dues start month.');
            }

            $old = $m->dues_start;
            $m->forceFill(['dues_start' => $month])->save();
            $this->audit($m, $by, 'start', 'dues_start', $old, $month, $reason);
            $this->memberAudit($m, $by, 'Funeral member no. '.$m->funeral_member_no.' dues start set to '.$month);

            return $m;
        });
    }

    private function lock(int $id): FuneralMembership
    {
        return FuneralMembership::lockForUpdate()->find($id) ?? throw new InvalidArgumentException('That funeral membership does not exist.');
    }

    private function reason(string $reason): string
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new InvalidArgumentException('A reason is needed.');
        }
        if (mb_strlen($reason) > self::MAX_REASON) {
            throw new InvalidArgumentException('The reason is too long ('.self::MAX_REASON.' characters at most).');
        }

        return $reason;
    }

    private function day(string $date): Carbon
    {
        $day = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? Carbon::createFromFormat('!Y-m-d', $date) : false;
        if (! $day || $day->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException('Enter the date as a real date, like 2027-01-31.');
        }

        return $day;
    }

    private function checkStart(string $month): void
    {
        if (! FuneralLevyRule::validMonth($month)) {
            throw new InvalidArgumentException('The start month must be a year and month like 2027-01.');
        }
        if ($month < self::EARLIEST_START || $month > self::latestStart()) {
            throw new InvalidArgumentException('The start month must be between '.self::EARLIEST_START.' and '.self::latestStart().'.');
        }
    }

    private function state(FuneralMembership $m): string
    {
        if ($m->withdrawal_date !== null) {
            return 'Withdrawn '.$m->withdrawal_date->toDateString();
        }

        return $m->is_active ? 'Active' : self::NOT_ACTIVE_UNDATED;
    }

    private function audit(FuneralMembership $m, User $by, string $source, string $field, ?string $old, string $new, string $reason): void
    {
        FuneralChange::create([
            'funeral_membership_id' => $m->id, 'member_id' => $m->member_id, 'user_id' => $by->id, 'user_name' => $by->name,
            'source' => $source, 'field' => $field, 'old_value' => $old, 'new_value' => $new, 'reason' => $reason,
        ]);
    }

    private function memberAudit(FuneralMembership $m, User $by, string $new): void
    {
        if ($m->member_id === null) {
            return;
        }
        MemberChange::create([
            'member_id' => $m->member_id, 'user_id' => $by->id, 'user_name' => $by->name, 'source' => 'funeral',
            'field' => FuneralLinker::MEMBER_FIELD, 'old_value' => 'Funeral member no. '.$m->funeral_member_no, 'new_value' => $new,
        ]);
    }
}
