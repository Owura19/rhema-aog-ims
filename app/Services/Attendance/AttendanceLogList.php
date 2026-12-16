<?php

namespace App\Services\Attendance;

use App\Models\AttendanceLog;
use Illuminate\Database\Eloquent\Builder;

/**
 * The records of the Attendance Logs page: the one place its filters and order are
 * defined, so the page and its exports can never disagree. Read-only.
 */
class AttendanceLogList
{
    /** @param array<string, string> $filters only the filters that are applied */
    private function __construct(private readonly array $filters, private readonly ?string $error)
    {
    }

    /** @param array<string, mixed> $input the request's query string */
    public static function from(array $input): self
    {
        $filters = [];
        foreach (['service_id', 'member_id', 'status'] as $key) {
            $value = $input[$key] ?? null;
            if (is_scalar($value) && trim((string) $value) !== '') {
                $filters[$key] = trim((string) $value);
            }
        }

        // Optional service dates, both ends included. A date that cannot be used is an error,
        // never a filter that is quietly dropped: that would list, and export, too much.
        $error = null;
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

    /** What is wrong with the dates asked for, or null. While set, the query finds nothing. */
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
            $query->where('status', $this->filters['status']);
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
}
