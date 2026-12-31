<?php

namespace App\Services\Funeral;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * The Standing column and filter on the Funeral index and holding pages. Read-only.
 *
 * Standing is an out-of-band map keyed by membership id (never set on a model). Without a filter the page is cut in SQL and
 * only the rows shown get a standing; with a filter every matching row gets one, then the list is filtered and paged here.
 */
class FuneralStandingColumn
{
    public const FILTERS = ['arrears', 'good', 'attention'];

    public const ATTENTION = ['start_needed', 'needs_review', 'levies_not_calculated'];

    public const PER_PAGE = 50;

    public function __construct(private readonly FuneralStanding $standing, private readonly FuneralFacts $facts) {}

    /** The chosen standing filter, or '' for all (anything odd means all). */
    public function filter(Request $request): string
    {
        $value = $request->query('standing');

        return is_string($value) && in_array($value, self::FILTERS, true) ? $value : '';
    }

    /** What the records run to, and whether that is stale. */
    public function meta(?CarbonInterface $asOf = null): array
    {
        $recordsTo = $this->facts->recordsTo();
        $recordsTo = $recordsTo ? Carbon::parse($recordsTo)->toDateString() : null;
        $today = Carbon::instance($asOf ?? now())->toDateString();

        return [
            'has_records' => $recordsTo !== null,
            'records_to' => $recordsTo,
            'as_of' => $today,
            'stale' => $recordsTo !== null && Carbon::parse($recordsTo)->addDays(31)->lt(Carbon::parse($today)),
        ];
    }

    /**
     * @param  iterable<\App\Models\FuneralMembership>  $memberships
     * @return array<int, array{verdict: string, owed: ?string}> keyed by membership id; "owed" only for a member in arrears
     */
    public function forRows(iterable $memberships, ?CarbonInterface $asOf = null): array
    {
        $out = [];
        foreach ($this->standing->forMany($memberships, $asOf) as $id => $s) {
            $out[$id] = [
                'verdict' => $s['verdict'],
                'owed' => $s['verdict'] === 'arrears' ? number_format(intdiv($s['total_owed']['cents'], 100)).'.'.str_pad((string) ($s['total_owed']['cents'] % 100), 2, '0', STR_PAD_LEFT) : null,
            ];
        }

        return $out;
    }

    public function matches(string $verdict, string $filter): bool
    {
        return match ($filter) {
            'arrears' => $verdict === 'arrears',
            'good' => $verdict === 'good',
            'attention' => in_array($verdict, self::ATTENTION, true),
            default => true,
        };
    }

    /**
     * Compute standing for every row, keep those matching $filter, and page them here.
     *
     * @return array{0: LengthAwarePaginator, 1: array<int, array>}
     */
    public function filteredPage(Collection $all, string $filter, Request $request, string $path): array
    {
        $standings = $this->forRows($all);
        $matching = $all->filter(fn ($m) => $this->matches($standings[$m->id]['verdict'], $filter))->values();
        $page = max(1, (int) $request->query('page', 1));
        $paginator = new LengthAwarePaginator(
            $matching->slice(($page - 1) * self::PER_PAGE, self::PER_PAGE)->values(), $matching->count(), self::PER_PAGE, $page,
            ['path' => $path, 'query' => $request->except('page')],
        );

        return [$paginator, array_intersect_key($standings, array_flip($paginator->getCollection()->pluck('id')->all()))];
    }
}
