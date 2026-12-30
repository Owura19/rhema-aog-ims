<?php

namespace App\Services\Funeral;

use App\Models\FuneralDuesPayment;
use App\Models\FuneralEvent;
use App\Models\FuneralLevyPayment;
use App\Models\FuneralMembership;
use Illuminate\Support\Facades\DB;

/**
 * Facts from the imported funeral records for one membership. No verdict (good standing, arrears) is
 * given: the records stop at the last import and only the funeral board can say what is owed.
 */
class FuneralFacts
{
    /** The latest payment date in the imported records ("records to ..."), or null when nothing is imported. */
    public function recordsTo(): ?string
    {
        $dates = array_filter([
            FuneralDuesPayment::where('status', 'COMPLETED')->max('payment_date'),
            FuneralLevyPayment::where('status', 'COMPLETED')->max('payment_date'),
        ]);

        return $dates === [] ? null : max($dates);
    }

    /**
     * @return array{
     *   months_paid: int, first_period: ?string, last_period: ?string, gaps: list<string>, gap_count: int,
     *   total_paid: string, last_payment_date: ?string, grid: array<int, array<int, bool>>,
     *   levies_paid: int, levies_total: string, events_total: int
     * }
     */
    public function for(FuneralMembership $membership): array
    {
        $dues = $membership->duesPayments()->where('status', 'COMPLETED')->get(['period', 'amount', 'payment_date']);
        $periods = $dues->pluck('period')->unique()->sort()->values();

        $gaps = [];
        if ($periods->count() > 1) {
            [$y, $m] = array_map('intval', explode('-', $periods->first()));
            [$ly, $lm] = array_map('intval', explode('-', $periods->last()));
            $have = $periods->flip();
            while ($y < $ly || ($y === $ly && $m <= $lm)) {
                $p = sprintf('%04d-%02d', $y, $m);
                if (! isset($have[$p])) {
                    $gaps[] = $p;
                }
                $m++;
                if ($m > 12) {
                    $m = 1;
                    $y++;
                }
            }
        }

        $grid = [];
        foreach ($periods as $p) {
            [$year, $month] = array_map('intval', explode('-', $p));
            $grid[$year][$month] = true;
        }
        ksort($grid);

        $levies = $membership->levyPayments()->where('status', 'COMPLETED')->get(['amount']);

        return [
            'months_paid' => $periods->count(),
            'first_period' => $periods->first(),
            'last_period' => $periods->last(),
            'gaps' => array_slice($gaps, 0, 24),
            'gap_count' => count($gaps),
            'total_paid' => $this->money($dues->pluck('amount')->all()),
            'last_payment_date' => $dues->max('payment_date')?->toDateString(),
            'grid' => $grid,
            'levies_paid' => $levies->count(),
            'levies_total' => $this->money($levies->pluck('amount')->all()),
            'events_total' => FuneralEvent::count(),
        ];
    }

    /** @param list<string|float> $amounts */
    private function money(array $amounts): string
    {
        $pesewas = 0;
        foreach ($amounts as $a) {
            $pesewas += (int) round(((float) $a) * 100);
        }

        return intdiv($pesewas, 100).'.'.str_pad((string) ($pesewas % 100), 2, '0', STR_PAD_LEFT);
    }
}
