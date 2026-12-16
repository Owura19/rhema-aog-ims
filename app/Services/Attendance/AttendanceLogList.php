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
    private function __construct(private readonly array $filters)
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

        return new self($filters);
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

        // Newest first. The id settles records saved in the same second, so pages don't overlap.
        return $query->orderByDesc('created_at')->orderByDesc('id');
    }
}
