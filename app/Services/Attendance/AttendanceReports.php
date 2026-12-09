<?php

namespace App\Services\Attendance;

use App\Models\ChurchService;
use App\Models\Member;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The four attendance reports, read from the attendance records. Every rule lives here and in
 * config/attendance.php. Read-only.
 *
 *  - Attended = a record whose status is in config('attendance.counted_statuses') (Present,
 *    Late). Absent and Excused marks never count. Members of any status, and removed
 *    members, are counted: a person who came, came.
 *  - People are counted once per Sunday: COUNT(DISTINCT member_id) over the counted records of
 *    every service that day. Per-service figures are never added up to make a day's figure
 *    (someone on two services would count twice).
 *  - Services: dated on a Sunday, today or earlier, not Cancelled. Their status does not matter
 *    (Completed is not required). A service's date is its own: never a punch's date.
 *  - A Sunday with services but no attendance record at all is "no data", not 0.
 *  - A tracked Sunday is a Sunday with at least one counted record.
 *  - The member list reports (absentees, member record) cover Active, non-removed members only.
 */
class AttendanceReports
{
    /** The member record's statuses, in the order they are checked. */
    public const STATUSES = ['New', 'Lapsed', 'Regular', 'Irregular', 'No record'];

    // ── 1. weekly summary ──────────────────────────────────────────────

    /**
     * The latest $weeks Sundays that had services, newest first: per slot (First, Second,
     * Joint) present / on time / late, any other service, and the day's unique people.
     *
     * @return array{slots: array<string, string>, sundays: list<array>}
     */
    public function weekly(int $weeks): array
    {
        $services = $this->sundayServices();
        $dates = $services->map(fn (ChurchService $s) => $s->service_date->toDateString())->unique()->sort()->values()->slice(-max(1, $weeks))->values();
        $services = $services->filter(fn (ChurchService $s) => $dates->contains($s->service_date->toDateString()));

        $ids = $services->pluck('id');
        $byStatus = DB::table('attendance_logs')->whereIn('church_service_id', $ids)->selectRaw('church_service_id, status, COUNT(*) c')
            ->groupBy('church_service_id', 'status')->get()->groupBy('church_service_id');
        $unique = $this->uniquePeoplePerDate($ids);

        $sundays = [];
        foreach ($dates->reverse() as $date) {
            $day = $services->filter(fn (ChurchService $s) => $s->service_date->toDateString() === $date);
            $slots = array_fill_keys(array_keys(config('attendance.slots')), null);
            $other = [];
            $logs = 0;

            foreach ($day as $service) {
                $counts = $this->serviceCounts($byStatus->get($service->id, collect()));
                $logs += $counts['logs'];
                $slot = $this->slotOf($service);

                if ($slot === null) {
                    $other[] = ['name' => $service->name, 'start' => substr($service->start_time, 0, 5)] + $counts;
                } elseif ($slots[$slot] === null) {
                    $slots[$slot] = $counts + ['services' => 1];
                } else {
                    // Two services in one slot (a duplicate) are shown together here; the day's figure is not.
                    foreach (['present', 'on_time', 'late', 'logs'] as $key) {
                        $slots[$slot][$key] += $counts[$key];
                    }
                    $slots[$slot]['services']++;
                }
            }

            $sundays[] = [
                'date'     => $date,
                'joint'    => $slots['joint'] !== null,
                'no_data'  => $logs === 0,
                'unique'   => (int) ($unique[$date] ?? 0),
                'slots'    => $slots,
                'other'    => $other,
                'services' => $day->count(),
            ];
        }

        return ['slots' => collect(config('attendance.slots'))->map(fn ($s) => $s['label'])->all(), 'sundays' => $sundays];
    }

    // ── 2. trend ───────────────────────────────────────────────────────

    /**
     * The latest $weeks Sundays, oldest first, each with the day's unique people and the change
     * against the Sunday before it (null when either Sunday has no data).
     *
     * @return list<array{date: string, joint: bool, no_data: bool, unique: int, services: int, change: ?int, change_percent: ?float}>
     */
    public function trend(int $weeks): array
    {
        $rows = [];
        $previous = null;

        foreach (array_reverse($this->weekly($weeks)['sundays']) as $sunday) {
            $comparable = $previous !== null && ! $previous['no_data'] && ! $sunday['no_data'];
            $change = $comparable ? $sunday['unique'] - $previous['unique'] : null;

            $rows[] = [
                'date'           => $sunday['date'],
                'joint'          => $sunday['joint'],
                'no_data'        => $sunday['no_data'],
                'unique'         => $sunday['unique'],
                'services'       => $sunday['services'],
                'change'         => $change,
                'change_percent' => $comparable && $previous['unique'] > 0 ? round($change / $previous['unique'] * 100, 1) : null,
            ];
            $previous = $sunday;
        }

        return $rows;
    }

    // ── 3. absentee follow-up ──────────────────────────────────────────

    /**
     * Active members who attended on an earlier tracked Sunday and not on the latest one, with
     * how many tracked Sundays in a row they have now missed. Most missed first.
     *
     * @return array{sunday: ?string, tracked: int, rows: list<array>, two_or_more: list<array>, needs: int}
     */
    public function absentees(): array
    {
        [$tracked, $byMember] = $this->attendance();
        $latest = $tracked->last();
        $result = ['sunday' => $latest, 'tracked' => $tracked->count(), 'rows' => [], 'two_or_more' => [], 'needs' => max(1, (int) config('attendance.missed_in_a_row'))];

        if ($tracked->count() < 2) {
            return $result;   // nobody can have "attended before" the only Sunday
        }

        $members = $this->activeMembers();
        $groups = $this->cellGroups($members->pluck('id'));
        $rows = [];

        foreach ($members as $member) {
            $dates = $byMember->get($member->id, []);
            if ($dates === [] || in_array($latest, $dates, true)) {
                continue;   // never attended, or attended the latest Sunday
            }

            $missed = 0;
            foreach ($tracked->reverse() as $date) {
                if (in_array($date, $dates, true)) {
                    break;
                }
                $missed++;
            }

            $rows[] = [
                'member_id'   => $member->member_id,
                'name'        => $member->full_name,
                'phone'       => $member->phone,
                'alt_phone'   => $member->alt_phone,
                'cell_groups' => $groups->get($member->id, collect())->implode(', '),
                'last'        => max($dates),
                'missed'      => $missed,
            ];
        }

        usort($rows, fn ($a, $b) => [$b['missed'], $a['name']] <=> [$a['missed'], $b['name']]);

        $result['rows'] = $rows;
        $result['two_or_more'] = array_values(array_filter($rows, fn ($r) => $r['missed'] >= $result['needs']));

        return $result;
    }

    // ── 4. member record ───────────────────────────────────────────────

    /**
     * Every Active member: tracked Sundays attended, how many were eligible, the percentage and
     * the status (config('attendance.member')).
     *
     * @return array{tracked: int, latest: ?string, rows: list<array>}
     */
    public function memberRecord(): array
    {
        [$tracked, $byMember] = $this->attendance();
        $rows = [];

        foreach ($this->activeMembers() as $member) {
            $rows[] = ['id' => $member->id, 'member_id' => $member->member_id, 'name' => $member->full_name]
                + $this->record($byMember->get($member->id, []), $member->date_joined?->toDateString(), $tracked);
        }

        usort($rows, fn ($a, $b) => strcasecmp($a['name'], $b['name']));

        return ['tracked' => $tracked->count(), 'latest' => $tracked->last(), 'rows' => $rows];
    }

    /**
     * One member's record, for the member's own page.
     *
     * @return array{attended: int, eligible: int, percent: ?float, status: string, last: ?string}
     */
    public function recordFor(Member $member): array
    {
        [$tracked, $byMember] = $this->attendance();

        return $this->record($byMember->get($member->id, []), $member->date_joined?->toDateString(), $tracked);
    }

    /**
     * A record from the tracked Sundays a member attended ($dates) and their date_joined.
     *
     * @return array{attended: int, eligible: int, percent: ?float, status: string, last: ?string}
     */
    public function record(array $dates, ?string $joined, Collection $tracked): array
    {
        $cfg = config('attendance.member');
        sort($dates);
        $first = $dates[0] ?? null;

        $window = $cfg['window'] ? $tracked->slice(-(int) $cfg['window'])->values() : $tracked->values();
        $start = collect([$joined, $first])->filter()->min();
        $eligible = $window->filter(fn (string $d) => $start === null || $d >= $start)->values();
        $attended = $eligible->filter(fn (string $d) => in_array($d, $dates, true))->count();
        $percent = $eligible->isEmpty() ? null : round($attended / $eligible->count() * 100, 1);

        $cutoff = $tracked->slice(-max(1, (int) $cfg['new_within']))->first();
        $recent = $tracked->slice(-max(1, (int) $cfg['lapsed_after']))->all();

        if ($cutoff !== null && (($first !== null && $first >= $cutoff) || ($joined !== null && $joined >= $cutoff))) {
            $status = 'New';
        } elseif ($dates !== [] && array_intersect($dates, $recent) === []) {
            $status = 'Lapsed';
        } elseif ($eligible->count() >= (int) $cfg['min_eligible'] && $attended * 100 >= (float) $cfg['regular_percent'] * $eligible->count()) {
            $status = 'Regular';
        } elseif ($dates !== []) {
            $status = 'Irregular';
        } else {
            $status = 'No record';
        }

        return ['attended' => $attended, 'eligible' => $eligible->count(), 'percent' => $percent, 'status' => $status, 'last' => $dates === [] ? null : end($dates)];
    }

    // ── headline numbers (for the sanity check after a deploy) ─────────

    /** @return array{sundays: list<array>, absentees: array, members: array<string, int>} */
    public function headlines(int $weeks = 4): array
    {
        $absent = $this->absentees();

        return [
            'sundays'   => $this->weekly($weeks)['sundays'],
            'absentees' => ['sunday' => $absent['sunday'], 'missed_latest' => count($absent['rows']), 'two_or_more' => count($absent['two_or_more'])],
            'members'   => collect($this->memberRecord()['rows'])->countBy('status')->all(),
        ];
    }

    // ── internals ──────────────────────────────────────────────────────

    /** Services on a Sunday, today or earlier, not cancelled, oldest first. */
    private function sundayServices(): Collection
    {
        return ChurchService::query()
            ->whereRaw('DAYOFWEEK(service_date) = 1')
            ->whereDate('service_date', '<=', today()->toDateString())
            ->where('status', '!=', 'Cancelled')
            ->orderBy('service_date')->orderBy('start_time')->orderBy('id')
            ->get();
    }

    /** @return array<string, int> Sunday date => distinct people with a counted record on its services */
    private function uniquePeoplePerDate(Collection $serviceIds): array
    {
        return DB::table('attendance_logs as l')
            ->join('church_services as s', 's.id', '=', 'l.church_service_id')
            ->whereIn('s.id', $serviceIds)
            ->whereIn('l.status', config('attendance.counted_statuses'))
            ->selectRaw('s.service_date as d, COUNT(DISTINCT l.member_id) as u')
            ->groupBy('s.service_date')
            ->pluck('u', 'd')->map(fn ($u) => (int) $u)->all();
    }

    /** @return array{present: int, on_time: int, late: int, logs: int} for one service, from its status counts */
    private function serviceCounts(Collection $rows): array
    {
        $counted = config('attendance.counted_statuses');
        $count = fn (string $status) => in_array($status, $counted, true) ? (int) ($rows->firstWhere('status', $status)->c ?? 0) : 0;

        return [
            'present' => (int) $rows->whereIn('status', $counted)->sum('c'),
            'on_time' => $count('Present'),
            'late'    => $count('Late'),
            'logs'    => (int) $rows->sum('c'),
        ];
    }

    /** The slot key (first / second / joint) of a service, or null for "Other services". */
    private function slotOf(ChurchService $service): ?string
    {
        $programs = collect(config('church_programs.programs'))->keyBy('key');
        $name = $this->plain($service->name);

        foreach (config('attendance.slots') as $key => $slot) {
            if ($name === $this->plain($programs->get($slot['program'])['name'] ?? $slot['name'])) {
                return $key;
            }
        }
        foreach (config('attendance.slots') as $key => $slot) {
            foreach ($slot['words'] as $word) {
                if (preg_match('/\b' . preg_quote($word, '/') . '\b/', $name)) {
                    return $key;
                }
            }
        }
        foreach (config('attendance.slots') as $key => $slot) {
            if (substr($service->start_time, 0, 5) === ($programs->get($slot['program'])['start_time'] ?? $slot['start'])) {
                return $key;
            }
        }

        return null;
    }

    private function plain(string $name): string
    {
        return trim(preg_replace('/\s+/', ' ', str_replace('sunday', '', mb_strtolower($name))));
    }

    /**
     * The tracked Sundays (oldest first) and, per member id, the tracked Sundays they attended.
     *
     * @return array{0: Collection<int, string>, 1: Collection<int, list<string>>}
     */
    private function attendance(): array
    {
        $rows = DB::table('attendance_logs as l')
            ->join('church_services as s', 's.id', '=', 'l.church_service_id')
            ->whereIn('l.status', config('attendance.counted_statuses'))
            ->whereRaw('DAYOFWEEK(s.service_date) = 1')
            ->whereDate('s.service_date', '<=', today()->toDateString())
            ->where('s.status', '!=', 'Cancelled')
            ->select('l.member_id', 's.service_date as d')->distinct()
            ->get();

        return [
            $rows->pluck('d')->unique()->sort()->values(),
            $rows->groupBy('member_id')->map(fn ($of) => $of->pluck('d')->unique()->sort()->values()->all()),
        ];
    }

    /** Active, non-removed members. */
    private function activeMembers(): Collection
    {
        return Member::where('membership_status', 'Active')
            ->get(['id', 'member_id', 'first_name', 'other_name', 'last_name', 'phone', 'alt_phone', 'date_joined']);
    }

    /** @return Collection<int, Collection<int, string>> member id => names of their active cell groups */
    private function cellGroups(Collection $memberIds): Collection
    {
        return DB::table('cell_group_members as cgm')
            ->join('cell_groups as g', 'g.id', '=', 'cgm.cell_group_id')
            ->where('cgm.status', 'Active')->where('g.status', 'Active')
            ->whereIn('cgm.member_id', $memberIds)
            ->orderBy('g.name')->select('cgm.member_id', 'g.name')->get()
            ->groupBy('member_id')->map(fn ($of) => $of->pluck('name')->unique()->values());
    }
}
