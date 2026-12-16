<?php

namespace App\Services\Attendance;

/**
 * Splits the rows of the Attendance Records PDF into pages. The view draws one table per page
 * (DomPDF runs out of memory on one long table), so the split has to know what fits on A4
 * landscape at 12px: 17 rows under the letterhead and 21 on every later page, fewer when
 * names or service names are long enough to wrap onto a second line.
 */
class AttendanceLogPdfPages
{
    public const FIRST_PAGE_ROWS = 17;

    public const PAGE_ROWS = 21;

    /** How many one-line rows' worth of height each page really has. */
    private const FIRST_PAGE_HEIGHT = 19.0;

    private const PAGE_HEIGHT = 24.0;

    /** A wrapped line adds this much of a one-line row's height. */
    private const EXTRA_LINE = 0.65;

    /** Characters that fit on one line of the columns whose text can be long. */
    private const LINE_LENGTHS = ['name' => 23, 'phone' => 14, 'service' => 22];

    /**
     * @param  array<int, array<string, string>>  $rows
     * @return list<array<int, array<string, string>>> at least one page; row keys are kept
     */
    public static function split(array $rows): array
    {
        $pages  = [];
        $page   = [];
        $height = 0.0;

        foreach ($rows as $n => $row) {
            $needs = 1 + self::EXTRA_LINE * (self::lines($row) - 1);
            $first = $pages === [];

            if ($page !== [] && (count($page) >= ($first ? self::FIRST_PAGE_ROWS : self::PAGE_ROWS)
                || $height + $needs > ($first ? self::FIRST_PAGE_HEIGHT : self::PAGE_HEIGHT))) {
                $pages[] = $page;
                $page    = [];
                $height  = 0.0;
            }

            $page[$n] = $row;
            $height  += $needs;
        }

        $pages[] = $page;

        return $pages;
    }

    /** @param array<string, string> $row */
    private static function lines(array $row): int
    {
        $lines = 1;
        foreach (self::LINE_LENGTHS as $column => $length) {
            $lines = max($lines, substr_count(wordwrap((string) ($row[$column] ?? ''), $length, "\n", true), "\n") + 1);
        }

        return $lines;
    }
}
