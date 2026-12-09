<?php

namespace Tests\Feature\Payroll;

use App\Models\PayrollRateSet;
use App\Models\PayrollTaxBandSet;
use App\Services\Payroll\PayrollCalculator;
use App\Services\Payroll\PayrollRatesResolver;
use App\Services\Payroll\PayrollSettingsMissing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Which rates and bands are in force for a month (placeholder figures only). */
class PayrollRatesResolverTest extends TestCase
{
    use PayrollConfigTrait;
    use RefreshDatabase;

    public function test_it_ships_empty_so_no_month_can_be_calculated(): void
    {
        $this->assertSame(0, PayrollRateSet::count());
        $this->assertSame(0, PayrollTaxBandSet::count());

        $resolver = new PayrollRatesResolver();
        $this->assertCount(2, $resolver->problemsFor('2027-01'));

        $this->expectException(PayrollSettingsMissing::class);
        $resolver->forPeriod('2027-01');
    }

    public function test_it_picks_the_latest_rows_on_or_before_the_first_of_the_month(): void
    {
        $this->seedRates('2027-01-01');
        $this->seedRates('2027-09-01', ['ssnit_employee_pct' => '6']);   // a later change

        $resolver = new PayrollRatesResolver();

        $this->assertSame('5.5000', $resolver->forPeriod('2027-01')['ssnit_employee_pct']);
        $this->assertSame('5.5000', $resolver->forPeriod('2027-08')['ssnit_employee_pct']);
        $this->assertSame('6.0000', $resolver->forPeriod('2027-09')['ssnit_employee_pct']);   // from the 1st: that month's run
        $this->assertSame('6.0000', $resolver->forPeriod('2028-02')['ssnit_employee_pct']);
    }

    public function test_a_change_dated_mid_month_starts_with_the_next_month(): void
    {
        $this->seedRates('2027-01-01');
        $this->seedRates('2027-09-15', ['ssnit_employee_pct' => '6']);

        $this->assertSame('5.5000', (new PayrollRatesResolver())->forPeriod('2027-09')['ssnit_employee_pct']);
        $this->assertSame('6.0000', (new PayrollRatesResolver())->forPeriod('2027-10')['ssnit_employee_pct']);
    }

    public function test_a_month_before_the_first_row_has_nothing_in_force(): void
    {
        $this->seedRates('2027-03-01');

        $this->assertCount(2, (new PayrollRatesResolver())->problemsFor('2027-02'));
        $this->assertSame([], (new PayrollRatesResolver())->problemsFor('2027-03'));
    }

    public function test_rates_without_bands_is_still_a_problem(): void
    {
        PayrollRateSet::create(['effective_from' => '2027-01-01', 'ssnit_employee_pct' => 5.5, 'ssnit_employer_pct' => 13, 'tier1_pct' => 13.5, 'tier2_pct' => 5]);

        $problems = (new PayrollRatesResolver())->problemsFor('2027-01');
        $this->assertCount(1, $problems);
        $this->assertStringContainsString('PAYE bands', $problems[0]);
    }

    public function test_the_config_it_returns_drives_the_calculator(): void
    {
        $this->seedRates('2027-01-01');
        $config = (new PayrollRatesResolver())->forPeriod('2027-01');

        $this->assertSame('2465.27', (new PayrollCalculator())->calculate('3000.00', $config)['net']);
        $this->assertNull($config['ssnit_max_insurable']);
        $this->assertCount(5, $config['bands']);
    }
}
