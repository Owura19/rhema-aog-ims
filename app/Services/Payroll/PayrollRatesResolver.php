<?php

namespace App\Services\Payroll;

use App\Models\PayrollRateSet;
use App\Models\PayrollTaxBandSet;

/**
 * Which SSNIT rates and PAYE bands are in force for a payroll month. Nothing is hard-coded: the
 * rate set and the band set with the latest `effective_from` on or before the 1st of the month apply.
 * A change dated mid-month therefore starts with the next month's run.
 */
class PayrollRatesResolver
{
    public function rateSetFor(string $period): ?PayrollRateSet
    {
        return PayrollRateSet::whereDate('effective_from', '<=', $period . '-01')->orderByDesc('effective_from')->first();
    }

    public function bandSetFor(string $period): ?PayrollTaxBandSet
    {
        return PayrollTaxBandSet::whereDate('effective_from', '<=', $period . '-01')->orderByDesc('effective_from')->with('bands')->first();
    }

    /** Plain-English reasons the month cannot be calculated ([] when everything is in force). @return list<string> */
    public function problemsFor(string $period): array
    {
        $label = date('F Y', strtotime($period . '-01'));
        $problems = [];

        if (! $this->rateSetFor($period)) {
            $problems[] = "No SSNIT rates are in force for {$label}. Add a rate set effective on or before 1 " . date('F Y', strtotime($period . '-01')) . ' in Payroll settings.';
        }

        $bands = $this->bandSetFor($period);
        if (! $bands || $bands->bands->isEmpty()) {
            $problems[] = "No PAYE bands are in force for {$label}. Add a band set effective on or before 1 {$label} in Payroll settings.";
        }

        return $problems;
    }

    /**
     * The calculator's config for the month, plus which rows it came from (kept on a finalised run).
     *
     * @throws PayrollSettingsMissing when the month has no rates or no bands
     */
    public function forPeriod(string $period): array
    {
        $problems = $this->problemsFor($period);
        if ($problems) {
            throw new PayrollSettingsMissing(implode(' ', $problems));
        }

        $rates = $this->rateSetFor($period);
        $bands = $this->bandSetFor($period);

        return [
            'period' => $period,
            'rate_set_id' => $rates->id,
            'rate_set_effective_from' => $rates->effective_from->toDateString(),
            'band_set_id' => $bands->id,
            'band_set_effective_from' => $bands->effective_from->toDateString(),
            'ssnit_employee_pct' => (string) $rates->ssnit_employee_pct,
            'ssnit_employer_pct' => (string) $rates->ssnit_employer_pct,
            'tier1_pct' => (string) $rates->tier1_pct,
            'tier2_pct' => (string) $rates->tier2_pct,
            'ssnit_min_insurable' => $rates->ssnit_min_insurable === null ? null : (string) $rates->ssnit_min_insurable,
            'ssnit_max_insurable' => $rates->ssnit_max_insurable === null ? null : (string) $rates->ssnit_max_insurable,
            'bands' => $bands->bands->map(fn ($b) => [
                'width' => $b->band_width === null ? null : (string) $b->band_width,
                'rate' => (string) $b->rate_pct,
            ])->all(),
        ];
    }
}
