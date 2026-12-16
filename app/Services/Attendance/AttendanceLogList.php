<?php

namespace App\Services\Attendance;

use App\Models\AttendanceLog;
use App\Models\ChurchService;
use App\Models\Member;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * The records of the Attendance Logs page: the one place its filters and order are
 * defined, so the page and its exports can never disagree. Read-only.
 */
class AttendanceLogList
{
    /** The columns of the exports: a row number, then the values of one row(). */
    public const COLUMNS = ['#', 'Member name', 'Member ID', 'Phone', 'Service', 'Service date', 'Status', 'Check-in time', 'Method'];

    /** The statuses an attendance record can have, in the order they are offered and named. */
    public const RECORD_STATUSES = ['Present', 'Late', 'Absent', 'Excused'];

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
        return array_keys(self::statusOptions());
    }

    /** What is wrong with the filters asked for, or null. While set, the query finds nothing. */
    public function error(): ?string
    {
        return $this->error;
    }

    /** The applied filters, as query-string parameters. */
    public function filters(): array
    {
        return $this->filters;
    }

    public function query(): Builder
    {
        $query = AttendanceLog::with(['member', 'churchService']);

        if (isset($this->filters['service_id'])) {
            $query->where('church_service_id', $this->filters['service_id']);
        }
        if (isset($this->filters['member_id'])) {
            $query->where('member_id', $this->filters['member_id']);
        }
        if (isset($this->filters['status'])) {
            $query->whereIn('status', $this->filters['status']);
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
        if ($this->error !== null) {
            $query->whereRaw('1 = 0');
        }

        // Newest first. The id settles records saved in the same second, so pages don't overlap.
        return $query->orderByDesc('created_at')->orderByDesc('id');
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
            $parts[] = 'Status: ' . implode(', ', array_map(fn (string $status) => self::statusOptions()[$status], $f['status']));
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
