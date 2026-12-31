<?php

namespace App\Services\Funeral;

use App\Models\FuneralMembership;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * The rows behind /funeral/arrears: every funeral membership's standing (FuneralStanding::forMany, a fixed number of
 * queries), then filtered and sorted in memory. Read-only. The summary and the needs-attention counts cover ALL memberships,
 * not just the filtered list.
 *
 * Names are shown as the Funeral pages already show them: a linked membership by its church member's name (as the Funeral
 * index does), a not-yet-linked one by the name on the funeral records (as the holding page does). No phone, no member ID.
 */
class FuneralArrearsList
{
    public const STATUSES = ['arrears', 'start_needed', 'needs_review', 'levies_not_calculated'];

    public const SORTS = ['total', 'months', 'oldest', 'levies', 'name', 'no'];

    public function __construct(private readonly FuneralStanding $standing, private readonly FuneralFacts $facts) {}

    /** @param array<string, mixed> $input the query string; anything odd falls back to the default */
    public function build(array $input, ?CarbonInterface $asOf = null): array
    {
        $filters = $this->filters($input);

        $memberships = FuneralMembership::query()
            ->leftJoin('members', 'members.id', '=', 'funeral_memberships.member_id')
            ->select('funeral_memberships.*', 'members.first_name as m_first', 'members.last_name as m_last')
            ->orderBy('funeral_memberships.funeral_member_no')->get();
        $standings = $this->standing->forMany($memberships, $asOf);
        $everPaid = array_flip(DB::table('funeral_levy_payments')->where('status', 'COMPLETED')->distinct()->pluck('funeral_membership_id')->all());

        $all = [];
        $summary = ['members' => $memberships->count(), 'in_arrears' => 0, 'good' => 0, 'before_months' => 0, 'before_cents' => 0, 'from_months' => 0, 'from_cents' => 0, 'levy_count' => 0, 'levy_cents' => 0];
        $attention = ['start_needed' => 0, 'needs_review' => 0, 'levies_not_calculated' => 0];
        foreach ($memberships as $m) {
            $s = $standings[$m->id];
            $all[] = $this->row($m, $s, isset($everPaid[$m->id]));

            $summary['in_arrears'] += $s['verdict'] === 'arrears' ? 1 : 0;
            $summary['good'] += $s['verdict'] === 'good' ? 1 : 0;
            $summary['before_months'] += $s['dues']['arrears_before']['months'];
            $summary['before_cents'] += $s['dues']['arrears_before']['cents'];
            $summary['from_months'] += $s['dues']['arrears_from']['months'];
            $summary['from_cents'] += $s['dues']['arrears_from']['cents'];
            $summary['levy_count'] += $s['levies']['unpaid_count'];
            $summary['levy_cents'] += $s['levies']['unpaid_cents'];
            $attention['start_needed'] += $s['verdict'] === 'start_needed' ? 1 : 0;
            $attention['needs_review'] += $s['verdict'] === 'needs_review' ? 1 : 0;
            $attention['levies_not_calculated'] += $s['levies']['calculated'] ? 0 : 1;
        }

        $first = $standings === [] ? null : reset($standings);
        $recordsTo = $first['records_to'] ?? $this->facts->recordsTo();
        $recordsTo = $recordsTo ? Carbon::parse($recordsTo)->toDateString() : null;
        $asOfDate = Carbon::instance($asOf ?? now())->toDateString();

        return [
            'filters' => $filters,
            'rows' => $this->sort($this->filter($all, $filters), $filters['sort']),
            'summary' => [
                'members' => $summary['members'], 'in_arrears' => $summary['in_arrears'], 'good' => $summary['good'],
                'before' => ['months' => $summary['before_months'], 'amount' => self::money($summary['before_cents']), 'amount_formatted' => self::formatted($summary['before_cents'])],
                'from' => ['months' => $summary['from_months'], 'amount' => self::money($summary['from_cents']), 'amount_formatted' => self::formatted($summary['from_cents'])],
                'levies' => ['count' => $summary['levy_count'], 'amount' => self::money($summary['levy_cents']), 'amount_formatted' => self::formatted($summary['levy_cents'])],
            ],
            'attention' => $attention,
            'meta' => [
                'has_records' => $recordsTo !== null,
                'records_to' => $recordsTo,
                'caption' => $recordsTo ? 'per records to '.Carbon::parse($recordsTo)->format('j M Y') : 'no funeral records imported',
                'as_of' => $asOfDate,
                'stale' => $recordsTo !== null && Carbon::parse($recordsTo)->addDays(31)->lt(Carbon::parse($asOfDate)),
                'cutover_label' => $this->cutoverLabel($first['dues']['cutover_month'] ?? null),
            ],
        ];
    }

    private function filters(array $input): array
    {
        $status = (string) ($input['status'] ?? '');
        $sort = (string) ($input['sort'] ?? '');
        $min = filter_var($input['min_months'] ?? null, FILTER_VALIDATE_INT);

        return [
            'q' => mb_substr(trim((string) ($input['q'] ?? '')), 0, 100),
            'min_months' => $min !== false && $min >= 1 ? min($min, 1200) : 0,
            'levies_only' => filter_var($input['levies_only'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'never_levy' => filter_var($input['never_levy'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'status' => in_array($status, self::STATUSES, true) ? $status : 'arrears',
            'sort' => in_array($sort, self::SORTS, true) ? $sort : 'total',
        ];
    }

    private function row(FuneralMembership $m, array $s, bool $everPaidALevy): array
    {
        $linked = $m->member_id !== null;
        $name = $linked ? trim(($m->m_first ?? '').' '.($m->m_last ?? '')) : trim((string) $m->full_name);
        $noFigures = in_array($s['verdict'], ['start_needed', 'needs_review'], true);
        $d = $s['dues'];
        $part = fn (array $p) => $noFigures ? null : ['months' => $p['months'], 'amount' => $p['amount'], 'cents' => $p['cents']];

        return [
            'id' => $m->id,
            'no' => (int) $m->funeral_member_no,
            'name' => $name !== '' ? $name : '—',
            'not_linked' => ! $linked,
            'withdrawn' => $s['withdrawn'],
            'verdict' => $s['verdict'],
            'levies_calculated' => $s['levies']['calculated'],
            'months' => $noFigures ? null : $d['months_unpaid'],
            'before' => $part($d['arrears_before']),
            'from' => $part($d['arrears_from']),
            'levy_count' => $s['levies']['unpaid_count'],
            'levy_amount' => $s['levies']['unpaid_amount'],
            'levy_cents' => $s['levies']['unpaid_cents'],
            'total_amount' => $noFigures ? null : $s['total_owed']['amount'],
            'total_cents' => $s['total_owed']['cents'],
            'oldest' => $d['oldest_unpaid'],
            'never_levy' => $s['levies']['owed_count'] > 0 && ! $everPaidALevy,
        ];
    }

    private function filter(array $rows, array $f): array
    {
        $q = mb_strtolower($f['q']);

        return array_values(array_filter($rows, function (array $r) use ($f, $q) {
            $inStatus = match ($f['status']) {
                'levies_not_calculated' => ! $r['levies_calculated'],
                default => $r['verdict'] === $f['status'],
            };

            return $inStatus
                && ($q === '' || (string) $r['no'] === $q || str_contains(mb_strtolower($r['name']), $q))
                && ($f['min_months'] === 0 || ($r['months'] !== null && $r['months'] >= $f['min_months']))
                && (! $f['levies_only'] || $r['levy_count'] > 0)
                && (! $f['never_levy'] || $r['never_levy']);
        }));
    }

    private function sort(array $rows, string $sort): array
    {
        usort($rows, function (array $a, array $b) use ($sort) {
            $by = match ($sort) {
                'months' => [$b['months'] ?? -1, $a['no']] <=> [$a['months'] ?? -1, $b['no']],
                'oldest' => [$a['oldest'] ?? '9999-99', $a['no']] <=> [$b['oldest'] ?? '9999-99', $b['no']],
                'levies' => [$b['levy_cents'], $a['no']] <=> [$a['levy_cents'], $b['no']],
                'name' => [mb_strtolower($a['name']), $a['no']] <=> [mb_strtolower($b['name']), $b['no']],
                'no' => $a['no'] <=> $b['no'],
                default => [$b['total_cents'], $b['months'] ?? -1, $a['no']] <=> [$a['total_cents'], $a['months'] ?? -1, $b['no']],
            };

            return $by;
        });

        return $rows;
    }

    private function cutoverLabel(?string $month): string
    {
        $month ??= Carbon::parse((string) config('funeral.cutover_date'))->format('Y-m');

        return substr($month, 5, 2) === '01' ? substr($month, 0, 4) : Carbon::createFromFormat('!Y-m', $month)->format('M Y');
    }

    private static function money(int $pesewas): string
    {
        return intdiv($pesewas, 100).'.'.str_pad((string) ($pesewas % 100), 2, '0', STR_PAD_LEFT);
    }

    private static function formatted(int $pesewas): string
    {
        return number_format(intdiv($pesewas, 100)).'.'.str_pad((string) ($pesewas % 100), 2, '0', STR_PAD_LEFT);
    }
}
