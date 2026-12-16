<?php

namespace App\Services\Attendance;

use App\Models\AttendanceLog;
use App\Models\ChurchService;
use App\Models\Member;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Carbon;

/**
 * The list behind the Attendance Logs page: the one place its filters and order are
 * defined, so the page and its exports can never disagree. Read-only.
 *
 * It has two parts, always in this order: attendance records, newest first (query()), and,
 * only when a non-attender status is asked for, the members with no record that day, A to Z
 * (see NonAttenders). paginate(), rows() and count() cover both.
 */
class AttendanceLogList
{
    /** The columns of the exports: a row number, then the values of one row(). */
    public const COLUMNS = ['#', 'Member name', 'Member ID', 'Phone', 'Service', 'Service date', 'Status', 'Check-in time', 'Method'];

    /** The statuses an attendance record can have, in the order they are offered and named. */
    public const RECORD_STATUSES = ['Present', 'Late', 'Absent', 'Excused'];

    public const CHOOSE_A_DAY = 'Choose one service or one date to see who did not attend.';

    public const NOTHING_RECORDED = 'No attendance has been recorded for this day';

    private bool $resolved = false;

    private ?string $dayError = null;

    private ?NonAttenders $nonAttenders = null;

    /** @var list<int> Absent records that stand for a member who did not attend */
    private array $absentIds = [];

    /** @param array<string, string|list<string>> $filters only the filters that are applied */
    private function __construct(private readonly array $filters, private readonly ?string $error)
    {
    }

    /** @param array<string, mixed> $input the request's query string */
    public static function from(array $input): self
    {
        $filters = [];
        foreach (['service_id', 'member_id'] as $key) {
            $value = $input[$key] ?? null;
            if (is_scalar($value) && trim((string) $value) !== '') {
                $filters[$key] = trim((string) $value);
            }
        }

        // A status or date that cannot be used is an error, never a filter that is quietly
        // dropped: that would list, and export, too much.
        $error = null;

        // Any number of statuses: ?status[]=Present&status[]=Late. A plain ?status=Late is one of them.
        $asked = [];
        foreach ((array) ($input['status'] ?? []) as $value) {
            if ($value === null || (is_string($value) && trim($value) === '')) {
                continue;
            }
            if (is_string($value) && in_array(trim($value), self::statuses(), true)) {
                $asked[] = trim($value);
            } else {
                $error ??= 'One of the statuses asked for does not exist.';
            }
        }
        if ($asked !== []) {
            $filters['status'] = array_values(array_intersect(self::statuses(), $asked));
        }

        // Optional service dates, both ends included.
        foreach (['from' => 'From', 'to' => 'To'] as $key => $label) {
            $value = $input[$key] ?? null;
            if ($value === null || $value === '') {
                continue;
            }
            if (is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                $filters[$key] = $value;
            } else {
                $error ??= "The {$label} date is not a valid date.";
            }
        }
        if ($error === null && isset($filters['from'], $filters['to']) && $filters['from'] > $filters['to']) {
            $error = 'The From date is after the To date.';
        }

        return new self($filters, $error);
    }

    /** @return array<string, string> every status that can be ticked: value in the URL => label */
    public static function statusOptions(): array
    {
        return array_combine(self::RECORD_STATUSES, self::RECORD_STATUSES);
    }

    /** @return list<string> */
    private static function statuses(): array
    {
        return array_keys(self::labels());
    }

    /** @return array<string, string> */
    private static function labels(): array
    {
        return array_combine(self::RECORD_STATUSES, self::RECORD_STATUSES) + NonAttenders::LABELS;
    }

    /** What is wrong with the filters asked for, or null. While set, the query finds nothing. */
    public function error(): ?string
    {
        $this->resolve();

        return $this->error ?? $this->dayError;
    }

    /** When a non-attender status is asked for: find the day, and who did not come on it. */
    private function resolve(): void
    {
        if ($this->resolved) {
            return;
        }
        $this->resolved = true;

        $asked = $this->filters['status'] ?? [];
        $ticked = array_intersect(array_keys(NonAttenders::LABELS), $asked);
        if ($ticked === [] || $this->error !== null) {
            return;
        }

        $from = $this->filters['from'] ?? null;
        $to   = $this->filters['to'] ?? null;

        if (isset($this->filters['service_id'])) {
            $service = ChurchService::find($this->filters['service_id']);
            $day     = $service?->service_date->toDateString();
            if ($day === null || ($from !== null && $day < $from) || ($to !== null && $day > $to)) {
                $this->dayError = self::CHOOSE_A_DAY;

                return;
            }
            if ($service->status === 'Cancelled') {
                $this->dayError = self::NOTHING_RECORDED;

                return;
            }
        } elseif ($from !== null && $from === $to) {
            $day = $from;
        } else {
            $this->dayError = self::CHOOSE_A_DAY;

            return;
        }

        // A day nobody recorded is "no data": it would otherwise list the whole church as absent.
        $services = NonAttenders::servicesOn($day);
        if ($day > today()->toDateString() || ! AttendanceLog::whereIn('church_service_id', $services->pluck('id'))->exists()) {
            $this->dayError = self::NOTHING_RECORDED;

            return;
        }

        $everyone = in_array(NonAttenders::DID_NOT_ATTEND, $ticked, true);
        $this->nonAttenders = new NonAttenders($day, $services, $everyone, in_array(NonAttenders::MISSED, $ticked, true), $this->filters['member_id'] ?? null);
        $this->absentIds    = $this->nonAttenders->absentRecordIds($this->filters['service_id'] ?? null);
    }

    /** The applied filters, as query-string parameters. */
    public function filters(): array
    {
        return $this->filters;
    }

    /** The records part of the list: attendance_logs rows only. */
    public function query(): Builder
    {
        $error = $this->error();
        $query = AttendanceLog::with(['member', 'churchService']);

        if (isset($this->filters['member_id'])) {
            $query->where('member_id', $this->filters['member_id']);
        }

        $asked = $this->filters['status'] ?? null;
        if ($asked === null) {
            $this->serviceAndDates($query);
        } else {
            // Ticked statuses are OR'ed. An Absent record that stands for a member who did not
            // attend comes in by id: it is chosen by the day, so it may be at another service.
            $query->where(function (Builder $any) use ($asked) {
                $any->whereIn('id', $this->absentIds);
                $recorded = array_values(array_intersect(self::RECORD_STATUSES, $asked));
                if ($recorded !== []) {
                    $any->orWhere(function (Builder $records) use ($recorded) {
                        $records->whereIn('status', $recorded);
                        $this->serviceAndDates($records);
                    });
                }
            });
        }
        if ($error !== null) {
            $query->whereRaw('1 = 0');
        }

        // Newest first. The id settles records saved in the same second, so pages don't overlap.
        return $query->orderByDesc('created_at')->orderByDesc('id');
    }

    private function serviceAndDates(Builder $query): void
    {
        if (isset($this->filters['service_id'])) {
            $query->where('church_service_id', $this->filters['service_id']);
        }
        if (isset($this->filters['from']) || isset($this->filters['to'])) {
            $query->whereHas('churchService', function (Builder $service) {
                if (isset($this->filters['from'])) {
                    $service->whereDate('service_date', '>=', $this->filters['from']);
                }
                if (isset($this->filters['to'])) {
                    $service->whereDate('service_date', '<=', $this->filters['to']);
                }
            });
        }
    }

    /** How many rows the whole list has: records and non-attenders. */
    public function count(): int
    {
        return $this->query()->count() + ($this->nonAttenders?->members()->count() ?? 0);
    }

    /** One page of the list. A page can hold the last records and the first non-attenders. */
    public function paginate(int $perPage): LengthAwarePaginator
    {
        $this->resolve();
        if ($this->nonAttenders === null) {
            return $this->query()->paginate($perPage)->withQueryString();
        }

        $records = $this->query()->count();
        $page    = Paginator::resolveCurrentPage();
        $offset  = ($page - 1) * $perPage;

        $items = $offset < $records ? $this->query()->offset($offset)->limit($perPage)->get()->toBase() : collect();
        if ($items->count() < $perPage) {
            $items = $items->concat($this->nonAttenders->members()
                ->offset(max(0, $offset - $records))->limit($perPage - $items->count())->get()
                ->map(fn (Member $member) => $this->nonAttenders->row($member)));
        }

        return (new LengthAwarePaginator($items, $records + $this->nonAttenders->members()->count(), $perPage, $page, ['path' => Paginator::resolveCurrentPath()]))
            ->withQueryString();
    }

    /**
     * Every record of the list as export values, numbered from 0, in the page's order.
     *
     * @return iterable<int, array<string, string>>
     */
    public function rows(): iterable
    {
        $n = 0;
        foreach ($this->query()->lazy(1000) as $log) {
            yield $n++ => $this->row($log);
        }
        if ($this->nonAttenders !== null) {
            foreach ($this->nonAttenders->members()->lazy(1000) as $member) {
                yield $n++ => $this->row($this->nonAttenders->row($member));
            }
        }
    }

    /** @return array<string, string> */
    private function row(AttendanceLog $log): array
    {
        return [
            'name'         => (string) $log->member->full_name,
            'member_id'    => (string) $log->member->member_id,
            'phone'        => (string) $log->member->phone,
            'service'      => (string) $log->churchService->name,
            'service_date' => $log->churchService->service_date->format('M d, Y'),
            'status'       => (string) $log->status,
            'check_in'     => $log->check_in_time ? $log->check_in_time->format('M d, Y g:i A') : '',
            'method'       => (string) $log->check_in_method,
        ];
    }

    /** The applied filters in words, for the top of an export. */
    public function description(): string
    {
        $f     = $this->filters;
        $parts = [];
        $day   = fn (string $date) => Carbon::parse($date)->format('M d, Y');

        if (isset($f['service_id'])) {
            $service = ChurchService::find($f['service_id']);
            $parts[] = 'Service: ' . ($service ? $service->name . ' (' . $service->service_date->format('M d, Y') . ')' : $f['service_id']);
        }
        if (isset($f['member_id'])) {
            $member  = Member::withTrashed()->find($f['member_id']);
            $parts[] = 'Member: ' . ($member ? $member->full_name : $f['member_id']);
        }
        if (isset($f['status'])) {
            $parts[] = 'Status: ' . implode(', ', array_map(fn (string $status) => self::labels()[$status], $f['status']));
        }
        if (isset($f['from'], $f['to'])) {
            $parts[] = $f['from'] === $f['to'] ? 'Service date: ' . $day($f['from']) : 'Service dates: ' . $day($f['from']) . ' to ' . $day($f['to']);
        } elseif (isset($f['from'])) {
            $parts[] = 'Service dates: from ' . $day($f['from']);
        } elseif (isset($f['to'])) {
            $parts[] = 'Service dates: up to ' . $day($f['to']);
        }

        return $parts === [] ? 'All records' : 'Filtered by ' . implode('; ', $parts);
    }
}
