<?php

namespace App\Services\Funeral;

use App\Models\FuneralMembership;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Where a funeral membership stands: dues owed and levies owed, from the imported AND the recorded rows.
 * Read-only: it never writes, and it does not touch the ledger.
 *
 * Dues. From dues_start to the last month that has ENDED (a month falls due once it is over), or to the
 * withdrawal month if that is earlier (a withdrawn member keeps arrears up to it). Each month owes the
 * rate in force that month (funeral_dues_rates); it is paid when its completed payments add up to at
 * least that rate. A part-paid month is unpaid and shows its shortfall; an overpayment does not carry
 * to the next month. Arrears are split at the cut-over month (config funeral.cutover_date): before it,
 * and from it. Months after the current one that are paid are "advance"; paid_through is the end of the
 * unbroken paid run that starts at the current month (null when the current month is unpaid).
 *
 * Levies. A membership owes the events it has a funeral_levy_liabilities row for (the backfill and, later,
 * the death-event screen write them). It is paid when completed levy payments reach the amount due;
 * what is owed is the amount still unpaid. When a membership SHOULD have a row for an imported event
 * (FuneralLevyRule) but has none, the levies are "not calculated" and the verdict is never "good".
 *
 * Verdict: needs_review (inactive but no withdrawal date: nobody can say when dues should stop, so none accrue
 * and a person must look), start_needed (no dues_start), arrears (any unpaid month or levy),
 * levies_not_calculated, good.
 * Every result says what the records run to, so a number is never read as final.
 *
 * Money is whole pesewas (ints) in the calculation, formatted as "12.50" in the result.
 */
class FuneralStanding
{
    /** Memberships read per set of queries; the answer does not depend on it. */
    public int $chunkSize = 500;

    public function __construct(
        private readonly FuneralDuesRates $rates,
        private readonly FuneralLevyRule $levyRule,
        private readonly FuneralFacts $facts,
    ) {}

    public function for(FuneralMembership $membership, ?CarbonInterface $asOf = null): array
    {
        return $this->forMany([$membership], $asOf)[$membership->id];
    }

    /**
     * @param  iterable<FuneralMembership>  $memberships
     * @return array<int, array> standing by membership id, in the order given
     */
    public function forMany(iterable $memberships, ?CarbonInterface $asOf = null): array
    {
        $list = [];
        foreach ($memberships as $membership) {
            $list[$membership->id] = $membership;
        }
        if ($list === []) {
            return [];
        }

        $asOf = Carbon::instance($asOf ?? now())->startOfDay();
        $recordsTo = $this->facts->recordsTo();
        $context = [
            'as_of' => $asOf->toDateString(),
            'current_month' => $asOf->format('Y-m'),
            'last_due_month' => self::addMonths($asOf->format('Y-m'), -1),
            'cutover_month' => $this->cutoverMonth(),
            'records_to' => $recordsTo ? Carbon::parse($recordsTo)->toDateString() : null,
            'caption' => $recordsTo ? 'per records to '.Carbon::parse($recordsTo)->format('j M Y') : 'no funeral records imported',
            // Imported events the liability rows must cover: the backfill's whole job.
            'expected_events' => DB::table('funeral_events')->where('status', 'ACTIVE')->where('origin', 'imported')->whereNotNull('date_recorded')
                ->get(['id', 'date_recorded'])->map(fn ($e) => [(int) $e->id, (string) $e->date_recorded])->all(),
        ];

        $results = [];
        foreach (array_chunk(array_keys($list), max(1, $this->chunkSize)) as $ids) {
            $paid = $this->duesPaid($ids);
            [$liabilities, $levyPaid] = [$this->liabilities($ids), $this->levyPaid($ids)];
            foreach ($ids as $id) {
                $results[$id] = $this->one($list[$id], $paid[$id] ?? [], $liabilities[$id] ?? [], $levyPaid[$id] ?? [], $context);
            }
        }

        // Back in the order given.
        return array_replace(array_flip(array_keys($list)), $results);
    }

    // ── one membership ──────────────────────────────────────────────────────

    private function one(FuneralMembership $m, array $paidByPeriod, array $liabilities, array $levyPaid, array $c): array
    {
        $start = FuneralLevyRule::validMonth($m->dues_start) ? $m->dues_start : null;
        $withdrawalMonth = $m->withdrawal_date?->format('Y-m');

        // Inactive with no withdrawal date: dues must not pile up silently, so none accrue until someone sets the date.
        $review = ! $m->is_active && $m->withdrawal_date === null;
        $dues = $this->dues($review ? null : $start, $withdrawalMonth, $paidByPeriod, $c);
        $levies = $this->levies($m, $liabilities, $levyPaid, $c);

        $verdict = match (true) {
            $review => 'needs_review',
            $start === null => 'start_needed',
            $dues['months_unpaid'] > 0 || $levies['unpaid_count'] > 0 => 'arrears',
            ! $levies['calculated'] => 'levies_not_calculated',
            default => 'good',
        };
        $owed = $dues['arrears_total']['cents'] + $levies['unpaid_cents'];

        return [
            'membership_id' => $m->id,
            'verdict' => $verdict,
            'as_of' => $c['as_of'],
            'records_to' => $c['records_to'],
            'per_records_to' => $c['caption'],
            'dues_start' => $start,
            'withdrawn' => $m->withdrawal_date !== null,
            'withdrawal_month' => $withdrawalMonth,
            'inactive' => ! $m->is_active,
            'needs_review' => $review ? 'inactive_undated' : null,
            'dues' => $dues,
            'levies' => $levies,
            'total_owed' => ['amount' => self::money($owed), 'cents' => $owed],
        ];
    }

    private function dues(?string $start, ?string $withdrawalMonth, array $paidByPeriod, array $c): array
    {
        $unpaid = [];
        $monthsDue = 0;
        $before = $from = 0;
        $beforeMonths = $fromMonths = 0;

        if ($start !== null) {
            $last = $withdrawalMonth !== null ? min($c['last_due_month'], $withdrawalMonth) : $c['last_due_month'];
            for ($period = $start; $period <= $last; $period = self::addMonths($period, 1)) {
                $monthsDue++;
                $owed = $this->rates->centsFor($period);
                $paid = $paidByPeriod[$period] ?? 0;
                if ($paid >= $owed) {
                    continue;
                }
                $unpaid[] = ['period' => $period, 'owed' => self::money($owed), 'paid' => self::money($paid), 'short' => self::money($owed - $paid)];
                if ($period < $c['cutover_month']) {
                    $before += $owed - $paid;
                    $beforeMonths++;
                } else {
                    $from += $owed - $paid;
                    $fromMonths++;
                }
            }
        }

        // The current month and anything paid ahead. A member who withdrew before this month has neither.
        $current = null;
        $paidThrough = null;
        $advance = [];
        $stillMember = $start !== null && ($withdrawalMonth === null || $withdrawalMonth >= $c['current_month']);
        if ($stillMember) {
            $owed = $this->rates->centsFor($c['current_month']);
            $paid = $paidByPeriod[$c['current_month']] ?? 0;
            $current = [
                'period' => $c['current_month'], 'owed' => self::money($owed), 'paid' => self::money($paid),
                'paid_in_full' => $paid >= $owed, 'due_after' => Carbon::createFromFormat('!Y-m', $c['current_month'])->endOfMonth()->toDateString(),
            ];
            foreach ($paidByPeriod as $period => $cents) {
                if ($period > $c['current_month'] && $cents > 0) {
                    $advance[] = $period;
                }
            }
            sort($advance);
            if ($paid >= $owed) {
                $paidThrough = $c['current_month'];
                for ($next = self::addMonths($paidThrough, 1); ($paidByPeriod[$next] ?? 0) >= $this->rates->centsFor($next) && ($paidByPeriod[$next] ?? 0) > 0; $next = self::addMonths($next, 1)) {
                    $paidThrough = $next;
                }
            }
        }

        $total = $before + $from;

        return [
            'months_due' => $monthsDue,
            'months_unpaid' => count($unpaid),
            'unpaid' => $unpaid,
            'oldest_unpaid' => $unpaid[0]['period'] ?? null,
            'arrears_before' => ['months' => $beforeMonths, 'amount' => self::money($before), 'cents' => $before],
            'arrears_from' => ['months' => $fromMonths, 'amount' => self::money($from), 'cents' => $from],
            'arrears_total' => ['months' => count($unpaid), 'amount' => self::money($total), 'cents' => $total],
            'cutover_month' => $c['cutover_month'],
            'current_month' => $current,
            'paid_through' => $paidThrough,
            'advance' => $advance,
            'advance_months' => count($advance),
        ];
    }

    private function levies(FuneralMembership $m, array $liabilities, array $levyPaid, array $c): array
    {
        $unpaid = [];
        $paidCount = 0;
        $unpaidCents = 0;
        foreach ($liabilities as $eventId => $l) {
            $paid = $levyPaid[$eventId] ?? 0;
            if ($paid >= $l['cents']) {
                $paidCount++;

                continue;
            }
            $unpaid[] = ['event_id' => $eventId, 'date' => $l['date'], 'name' => $l['name'], 'due' => self::money($l['cents']), 'paid' => self::money($paid), 'short' => self::money($l['cents'] - $paid)];
            $unpaidCents += $l['cents'] - $paid;
        }
        usort($unpaid, fn ($a, $b) => [$a['date'], $a['event_id']] <=> [$b['date'], $b['event_id']]);

        $missing = 0;
        foreach ($c['expected_events'] as [$eventId, $date]) {
            if (! isset($liabilities[$eventId]) && $this->levyRule->owes($m->dues_start, $m->withdrawal_date, (bool) $m->is_active, $date)) {
                $missing++;
            }
        }

        return [
            'calculated' => $missing === 0,
            'missing' => $missing,
            'owed_count' => count($liabilities),
            'paid_count' => $paidCount,
            'unpaid_count' => count($unpaid),
            'unpaid_amount' => self::money($unpaidCents),
            'unpaid_cents' => $unpaidCents,
            'unpaid' => $unpaid,
        ];
    }

    // ── what the records hold (completed rows only, voided ones are ignored) ─

    /** @return array<int, array<string, int>> membership id => period => pesewas paid */
    private function duesPaid(array $ids): array
    {
        $out = [];
        $rows = DB::table('funeral_dues_payments')->whereIn('funeral_membership_id', $ids)->where('status', 'COMPLETED')
            ->groupBy('funeral_membership_id', 'period')
            ->selectRaw('funeral_membership_id as mid, period, CAST(SUM(ROUND(amount * 100)) AS SIGNED) as cents')->get();
        foreach ($rows as $r) {
            $out[(int) $r->mid][$r->period] = (int) $r->cents;
        }

        return $out;
    }

    /** @return array<int, array<int, array{cents: int, date: string, name: string}>> membership id => event id => liability */
    private function liabilities(array $ids): array
    {
        $out = [];
        $rows = DB::table('funeral_levy_liabilities as l')->join('funeral_events as e', 'e.id', '=', 'l.funeral_event_id')
            ->where('e.status', 'ACTIVE')->whereIn('l.funeral_membership_id', $ids)
            ->selectRaw('l.funeral_membership_id as mid, e.id as event_id, e.date_recorded, e.deceased_name, CAST(ROUND(l.amount_due * 100) AS SIGNED) as cents')->get();
        foreach ($rows as $r) {
            $out[(int) $r->mid][(int) $r->event_id] = ['cents' => (int) $r->cents, 'date' => (string) $r->date_recorded, 'name' => (string) $r->deceased_name];
        }

        return $out;
    }

    /** @return array<int, array<int, int>> membership id => event id => pesewas paid */
    private function levyPaid(array $ids): array
    {
        $out = [];
        $rows = DB::table('funeral_levy_payments')->whereIn('funeral_membership_id', $ids)->where('status', 'COMPLETED')
            ->groupBy('funeral_membership_id', 'funeral_event_id')
            ->selectRaw('funeral_membership_id as mid, funeral_event_id as event_id, CAST(SUM(ROUND(amount * 100)) AS SIGNED) as cents')->get();
        foreach ($rows as $r) {
            $out[(int) $r->mid][(int) $r->event_id] = (int) $r->cents;
        }

        return $out;
    }

    // ── helpers ─────────────────────────────────────────────────────────────

    private function cutoverMonth(): string
    {
        try {
            return Carbon::parse((string) config('funeral.cutover_date'))->format('Y-m');
        } catch (\Throwable) {
            return '2027-01';
        }
    }

    /** @param string $period YYYY-MM */
    private static function addMonths(string $period, int $n): string
    {
        $index = ((int) substr($period, 0, 4)) * 12 + ((int) substr($period, 5, 2)) - 1 + $n;

        return sprintf('%04d-%02d', intdiv($index, 12), $index % 12 + 1);
    }

    private static function money(int $pesewas): string
    {
        $sign = $pesewas < 0 ? '-' : '';
        $pesewas = abs($pesewas);

        return $sign.intdiv($pesewas, 100).'.'.str_pad((string) ($pesewas % 100), 2, '0', STR_PAD_LEFT);
    }
}
