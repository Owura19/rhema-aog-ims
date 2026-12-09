<?php

namespace Tests\Feature\Payroll;

use App\Models\PayrollRateSet;
use App\Models\PayrollTaxBandSet;

/**
 * PLACEHOLDER rates and bands for tests only (NOT the official GRA figures): the real ones are entered
 * by the church in Payroll settings.
 */
trait PayrollConfigTrait
{
    /** First 588 at 0%, next 110 at 5%, next 130 at 10%, next 3,166.67 at 17.5%, the rest at 25%. */
    protected function placeholderBands(): array
    {
        return [
            ['width' => '588.00', 'rate' => '0.0000'],
            ['width' => '110.00', 'rate' => '5.0000'],
            ['width' => '130.00', 'rate' => '10.0000'],
            ['width' => '3166.67', 'rate' => '17.5000'],
            ['width' => null, 'rate' => '25.0000'],
        ];
    }

    protected function placeholderConfig(array $overrides = []): array
    {
        return $overrides + [
            'ssnit_employee_pct' => '5.5000', 'ssnit_employer_pct' => '13.0000', 'tier1_pct' => '13.5000', 'tier2_pct' => '5.0000',
            'ssnit_min_insurable' => null, 'ssnit_max_insurable' => null,
            'bands' => $this->placeholderBands(),
        ];
    }

    /** Puts a rate set and a band set (placeholder figures) in force from $from. */
    protected function seedRates(string $from = '2027-01-01', array $rateOverrides = [], ?array $bands = null): void
    {
        PayrollRateSet::create($rateOverrides + [
            'effective_from' => $from, 'ssnit_employee_pct' => '5.5', 'ssnit_employer_pct' => '13', 'tier1_pct' => '13.5', 'tier2_pct' => '5',
        ]);

        $set = PayrollTaxBandSet::create(['effective_from' => $from]);
        foreach ($bands ?? $this->placeholderBands() as $i => $band) {
            $set->bands()->create(['position' => $i + 1, 'band_width' => $band['width'], 'rate_pct' => $band['rate']]);
        }
    }
}
