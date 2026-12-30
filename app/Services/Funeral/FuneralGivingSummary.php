<?php

namespace App\Services\Funeral;

use App\Models\FuneralMembership;
use App\Models\Member;
use Carbon\Carbon;

/**
 * The "Funeral Board" section of a member's Giving Statement: one block per funeral membership linked to the
 * member, with the dues and levies paid between From and To (both included, on the funeral payment_date).
 * Read-only; voided payments are left out; nothing here feeds the giving totals.
 */
class FuneralGivingSummary
{
    /**
     * @return null|array{records_to: string, blocks: list<array>}  null when the member has no funeral membership
     */
    public function for(Member $member, ?string $from, ?string $to): ?array
    {
        $memberships = FuneralMembership::where('member_id', $member->id)->orderBy('funeral_member_no')->get();
        $recordsTo = app(FuneralFacts::class)->recordsTo();
        if ($memberships->isEmpty() || $recordsTo === null) {
            return null;
        }

        $blocks = [];
        foreach ($memberships as $m) {
            $dues = $m->duesPayments()->where('status', 'COMPLETED')
                ->when($from, fn ($q) => $q->whereDate('payment_date', '>=', $from))
                ->when($to, fn ($q) => $q->whereDate('payment_date', '<=', $to))
                ->orderBy('payment_date')->orderBy('period')->get();
            $levies = $m->levyPayments()->where('status', 'COMPLETED')->with('event')
                ->when($from, fn ($q) => $q->whereDate('payment_date', '>=', $from))
                ->when($to, fn ($q) => $q->whereDate('payment_date', '<=', $to))
                ->orderBy('payment_date')->get();

            $rows = $dues->map(fn ($d) => ['date' => $d->payment_date, 'type' => 'Dues', 'what' => $this->monthLabel($d->period), 'amount' => (string) $d->amount, 'sort' => 0])
                ->concat($levies->map(fn ($l) => ['date' => $l->payment_date, 'type' => 'Levy', 'what' => $l->event?->deceased_name ?? 'Levy', 'amount' => (string) $l->amount, 'sort' => 1]))
                ->sortBy([['date', 'asc'], ['sort', 'asc']])->values()->all();

            $blocks[] = [
                'label' => $m->full_name,
                'funeral_member_no' => $m->funeral_member_no,
                'dues_count' => $dues->count(),
                'dues_total' => $this->money($dues->pluck('amount')->all()),
                'periods' => $this->periodRanges($dues->pluck('period')->unique()->sort()->values()->all()),
                'levy_count' => $levies->count(),
                'levy_total' => $this->money($levies->pluck('amount')->all()),
                'events' => $levies->map(fn ($l) => $l->event?->deceased_name)->filter()->unique()->values()->all(),
                'rows' => $rows,
            ];
        }

        return ['records_to' => $recordsTo, 'blocks' => $blocks];
    }

    /** "2026-01" -> "Jan 2026" */
    private function monthLabel(string $period): string
    {
        return Carbon::createFromFormat('!Y-m', $period)->format('M Y');
    }

    /** ["2026-01","2026-02","2026-03","2026-05"] -> "Jan 2026 to Mar 2026, May 2026" */
    private function periodRanges(array $periods): string
    {
        $ranges = [];
        $start = $prev = null;
        foreach ($periods as $p) {
            if ($prev !== null && Carbon::createFromFormat('!Y-m', $prev)->addMonth()->format('Y-m') === $p) {
                $prev = $p;

                continue;
            }
            if ($start !== null) {
                $ranges[] = $this->range($start, $prev);
            }
            $start = $prev = $p;
        }
        if ($start !== null) {
            $ranges[] = $this->range($start, $prev);
        }

        return implode(', ', $ranges);
    }

    private function range(string $a, string $b): string
    {
        return $a === $b ? $this->monthLabel($a) : $this->monthLabel($a).' to '.$this->monthLabel($b);
    }

    private function money(array $amounts): string
    {
        $pesewas = 0;
        foreach ($amounts as $a) {
            $pesewas += (int) round(((float) $a) * 100);
        }

        return intdiv($pesewas, 100).'.'.str_pad((string) ($pesewas % 100), 2, '0', STR_PAD_LEFT);
    }
}
