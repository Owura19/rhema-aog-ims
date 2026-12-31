<?php

namespace App\Services\Funeral;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The monthly dues rate in force for a month, from funeral_dues_rates (effective-dated: a row applies
 * from its month until the next row's month). A month before the earliest row uses the earliest rate.
 * Read once per instance. Amounts are whole pesewas. Stops loudly when no rate exists, because
 * "no rate" must never read as "nothing owed".
 */
class FuneralDuesRates
{
    /** @var list<array{0: string, 1: int}>|null ascending [effective_from, pesewas] */
    private ?array $rows = null;

    /** @param string $period YYYY-MM */
    public function centsFor(string $period): int
    {
        $rows = $this->rows();
        $cents = $rows[0][1];
        foreach ($rows as [$from, $amount]) {
            if ($from > $period) {
                break;
            }
            $cents = $amount;
        }

        return $cents;
    }

    /** @return list<array{0: string, 1: int}> */
    private function rows(): array
    {
        if ($this->rows === null) {
            $this->rows = DB::table('funeral_dues_rates')->orderBy('effective_from')->get(['effective_from', 'amount'])
                ->map(fn ($r) => [(string) $r->effective_from, (int) round(((float) $r->amount) * 100)])->all();
        }
        if ($this->rows === []) {
            $this->rows = null;
            throw new RuntimeException('No funeral dues rates are configured (funeral_dues_rates is empty).');
        }

        return $this->rows;
    }
}
