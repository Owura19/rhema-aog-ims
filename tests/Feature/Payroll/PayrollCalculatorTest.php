<?php

namespace Tests\Feature\Payroll;

use App\Services\Payroll\PayrollCalculator;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/** Pure arithmetic: no database. Bands here are PLACEHOLDERS, not the official GRA bands. */
class PayrollCalculatorTest extends TestCase
{
    use PayrollConfigTrait;

    private function calc(string $basic, array $overrides = []): array
    {
        return (new PayrollCalculator())->calculate($basic, $this->placeholderConfig($overrides));
    }

    public function test_the_worked_example_for_3000(): void
    {
        $this->assertSame([
            'basic' => '3000.00', 'ssnit_base' => '3000.00',
            'ssnit_employee' => '165.00', 'ssnit_employer' => '390.00', 'tier1' => '405.00', 'tier2' => '150.00',
            'taxable' => '2835.00', 'paye' => '369.73', 'net' => '2465.27',
        ], $this->calc('3000.00'));
    }

    public function test_paye_is_rounded_once_on_the_total_not_per_band(): void
    {
        // Two bands of 1.00 at 0.5% are 0.005 each. Rounding each would give 0.01 + 0.01 = 0.02; once on the sum is 0.01.
        $bands = [['width' => '1.00', 'rate' => '0.5'], ['width' => '1.00', 'rate' => '0.5'], ['width' => null, 'rate' => '0']];
        $r = $this->calc('2.00', ['ssnit_employee_pct' => '0', 'ssnit_employer_pct' => '0', 'tier1_pct' => '0', 'tier2_pct' => '0', 'bands' => $bands]);

        $this->assertSame('2.00', $r['taxable']);
        $this->assertSame('0.01', $r['paye']);
    }

    public function test_half_a_pesewa_rounds_up(): void
    {
        // 5.5% of 0.10 = 0.0055 -> 0.01 (the 3,000 example's PAYE, 369.725, also rounds up to 369.73)
        $this->assertSame('0.01', $this->calc('0.10')['ssnit_employee']);
        // 5.5% of 0.09 = 0.00495 -> 0.00
        $this->assertSame('0.00', $this->calc('0.09')['ssnit_employee']);
    }

    public function test_the_tiers_always_add_up_to_the_full_ssnit_contribution(): void
    {
        foreach (['1234.57', '999.99', '3333.33', '10000.01', '0.99', '4567.89'] as $basic) {
            $r = $this->calc($basic);
            $this->assertSame(
                PayrollCalculator::toPesewas($r['ssnit_employee']) + PayrollCalculator::toPesewas($r['ssnit_employer']),
                PayrollCalculator::toPesewas($r['tier1']) + PayrollCalculator::toPesewas($r['tier2']),
                "tiers for {$basic}",
            );
        }
    }

    public function test_a_salary_inside_the_zero_band_pays_no_paye(): void
    {
        // taxable = 600 - 33 = 567, under the 588 zero band
        $r = $this->calc('600.00');
        $this->assertSame('33.00', $r['ssnit_employee']);
        $this->assertSame('567.00', $r['taxable']);
        $this->assertSame('0.00', $r['paye']);
        $this->assertSame('567.00', $r['net']);
    }

    public function test_the_last_open_ended_band_takes_everything_above(): void
    {
        // taxable 10,000: 5.50 + 13.00 + 3166.67 x 17.5% (554.16725) + (10000 - 3994.67) x 25% (1501.3325) = 2074.0
        $r = $this->calc('10582.01');   // employee 582.01 (5.5% = 582.01055 -> 582.01); taxable 10000.00
        $this->assertSame('10000.00', $r['taxable']);
        $this->assertSame('2074.00', $r['paye']);   // 5.5+13+554.16725+1501.3325 = 2074.00 exactly
    }

    public function test_the_insurable_cap_limits_the_ssnit_base_only(): void
    {
        $r = $this->calc('5000.00', ['ssnit_max_insurable' => '4000.00']);

        $this->assertSame('4000.00', $r['ssnit_base']);
        $this->assertSame('220.00', $r['ssnit_employee']);    // 5.5% of 4000
        $this->assertSame('520.00', $r['ssnit_employer']);
        $this->assertSame('4780.00', $r['taxable']);          // PAYE base is basic - employee SSNIT, not the capped base
    }

    public function test_the_insurable_floor_raises_the_base(): void
    {
        $r = $this->calc('300.00', ['ssnit_min_insurable' => '500.00']);

        $this->assertSame('500.00', $r['ssnit_base']);
        $this->assertSame('27.50', $r['ssnit_employee']);
        $this->assertSame('272.50', $r['taxable']);
    }

    public function test_empty_min_and_max_mean_no_limit(): void
    {
        $this->assertSame('3000.00', $this->calc('3000.00', ['ssnit_min_insurable' => '', 'ssnit_max_insurable' => null])['ssnit_base']);
    }

    public function test_zero_salary_is_all_zeros(): void
    {
        $this->assertSame(['0.00'], array_values(array_unique($this->calc('0.00'))));
    }

    public function test_net_pay_never_adds_the_employer_share(): void
    {
        $r = $this->calc('3000.00');
        $this->assertSame('2465.27', $r['net']);
        $this->assertSame('390.00', $r['ssnit_employer']);
    }

    public function test_bands_that_end_before_the_income_are_an_error(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new PayrollCalculator())->calculate('3000.00', $this->placeholderConfig(['bands' => [['width' => '588.00', 'rate' => '0']]]));
    }

    public function test_money_with_more_than_two_decimals_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        PayrollCalculator::toPesewas('10.005');
    }
}
