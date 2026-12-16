<?php

namespace App\Services\Attendance;

use App\Models\AttendanceLog;
use App\Models\ChurchService;
use App\Models\Member;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Who did not come on one day. Read-only.
 *
 * It is worked out per day, over every service that day which is not cancelled, so someone
 * who came to the second service did not miss the first. It covers Active, non-removed
 * members who had joined by then (no join date means they had), in two groups:
 *
 *  - no record at all that day: they become rows of their own (members());
 *  - marked Absent that day, and not Present, Late or Excused: their Absent record is the
 *    row (absentRecordIds()).
 *
 * "Attended before" is the absentee follow-up report's idea of it: a counted record
 * (config attendance.counted_statuses) on an earlier Sunday.
 */
class NonAttenders
{
    public const DID_NOT_ATTEND = 'did_not_attend';

    public const MISSED = 'missed_after_attending';

    /** Value in the URL => the label on the tick box, in the list and in the files. */
    public const LABELS = [
        self::DID_NOT_ATTEND => 'Did not attend',
        self::MISSED         => 'Missed after attending before',
    ];

    /** @param Collection<int, ChurchService> $services the day's services that are not cancelled */
    public function __construct(
        private readonly string $day,
        private readonly Collection $services,
        private readonly bool $everyone,
        private readonly bool $markMissed,
        private readonly ?string $memberId,
    ) {
    }

    /** @return Collection<int, ChurchService> */
    public static function servicesOn(string $day): Collection
    {
        return ChurchService::whereDate('service_date', $day)->where('status', '!=', 'Cancelled')->get();
    }

    /** Members with no record at all that day, A to Z. */
    public function members(): Builder
    {
        $query = $this->eligible()->whereNotExists(fn (QueryBuilder $logs) => $this->logsThatDay($logs));

        if ($this->markMissed) {
            $query->select('members.*')->selectSub($this->attendedBefore(DB::query())->selectRaw('1')->limit(1), 'attended_before');
        }

        return $query->orderByRaw("CONCAT_WS(' ', first_name, NULLIF(other_name, ''), last_name)")->orderBy('members.id');
    }

    /**
     * One Absent record per member marked Absent that day: the one at $preferService when
     * there is one, otherwise the latest.
     *
     * @return list<int>
     */
    public function absentRecordIds(?string $preferService): array
    {
        $members = $this->eligible()
            ->whereNotExists(fn (QueryBuilder $logs) => $this->logsThatDay($logs)->where('l.status', '!=', 'Absent'))
            ->select('members.id');

        return AttendanceLog::query()
            ->whereIn('church_service_id', $this->services->pluck('id'))
            ->where('status', 'Absent')
            ->whereIn('member_id', $members)
            ->groupBy('member_id')
            ->selectRaw('COALESCE(MAX(CASE WHEN church_service_id = ? THEN id END), MAX(id)) AS id', [$preferService])
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** A member with no record, in the shape of a record for the list. Never saved. */
    public function row(Member $member): AttendanceLog
    {
        $missed = ! $this->everyone || ($this->markMissed && $member->getAttribute('attended_before'));

        $row = new AttendanceLog(['status' => self::LABELS[$missed ? self::MISSED : self::DID_NOT_ATTEND]]);
        $row->setRelation('member', $member);
        $row->setRelation('churchService', $this->services->count() === 1
            ? $this->services->first()
            : new ChurchService(['name' => 'All services', 'service_date' => $this->day]));

        return $row;
    }

    private function eligible(): Builder
    {
        $query = Member::query()
            ->where('membership_status', 'Active')
            ->where(fn (Builder $q) => $q->whereNull('date_joined')->orWhereDate('date_joined', '<=', $this->day));

        if ($this->memberId !== null) {
            $query->where('members.id', $this->memberId);
        }
        if (! $this->everyone) {
            $query->whereExists(fn (QueryBuilder $logs) => $this->attendedBefore($logs));
        }

        return $query;
    }

    private function logsThatDay(QueryBuilder $logs): QueryBuilder
    {
        return $logs->from('attendance_logs as l')
            ->whereColumn('l.member_id', 'members.id')
            ->whereIn('l.church_service_id', $this->services->pluck('id'));
    }

    private function attendedBefore(QueryBuilder $logs): QueryBuilder
    {
        return $logs->from('attendance_logs as b')
            ->join('church_services as bs', 'bs.id', '=', 'b.church_service_id')
            ->whereColumn('b.member_id', 'members.id')
            ->whereIn('b.status', config('attendance.counted_statuses'))
            ->whereRaw('DAYOFWEEK(bs.service_date) = 1')
            ->whereDate('bs.service_date', '<', $this->day)
            ->whereDate('bs.service_date', '<=', today()->toDateString())
            ->where('bs.status', '!=', 'Cancelled');
    }
}
