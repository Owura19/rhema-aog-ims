<?php

namespace App\Services\Payroll;

use InvalidArgumentException;

/**
 * One person's monthly pay from their basic salary. Pure: no database, no clock, no floats.
 *
 * Config (as PayrollRatesResolver::forPeriod() returns it, and as a finalised run stores it):
 *   ssnit_employee_pct, ssnit_employer_pct, tier1_pct, tier2_pct  e.g. '5.5000' (percent)
 *   ssnit_min_insurable, ssnit_max_insurable                      '1234.50' or null (no limit)
 *   bands                                                         list of ['width' => '110.00'|null, 'rate' => '5.0000'];
 *                                                                 the last band is open-ended (width null)
 *
 * Rules:
 *  - Everything is counted in whole pesewas; a percentage is applied exactly and rounded half up to
 *    the pesewa. Rates have 4 decimals, so a percentage of an amount is an exact integer fraction.
 *  - SSNIT is worked on the basic salary clamped to the optional min/max insurable earnings.
 *  - Employee SSNIT is rounded first. Taxable income = basic - that rounded employee SSNIT (never below 0).
 *  - PAYE is added up across the bands unrounded and rounded ONCE at the end, not band by band.
 *  - Tier 2 is rounded on its own; Tier 1 = (employee + employer) - Tier 2, so the tiers always add up
 *    to the full SSNIT contribution to the pesewa.
 *  - Net pay = basic - employee SSNIT - PAYE. The employer share is paid on top and not deducted.
 */
class PayrollCalculator
{
    /** @return array{basic: string, ssnit_base: string, ssnit_employee: string, ssnit_employer: string, tier1: string, tier2: string, taxable: string, paye: string, net: string} */
    public function calculate(string $basicSalary, array $config): array
    {
        $basic = self::toPesewas($basicSalary);
        if ($basic < 0) {
            throw new InvalidArgumentException('A salary cannot be negative.');
        }

        $base = $basic;
        $min = $config['ssnit_min_insurable'] ?? null;
        $max = $config['ssnit_max_insurable'] ?? null;
        if ($min !== null && $min !== '' && $base < self::toPesewas($min)) {
            $base = self::toPesewas($min);
        }
        if ($max !== null && $max !== '' && $base > self::toPesewas($max)) {
            $base = self::toPesewas($max);
        }

        $employee = self::percentOf($base, self::toRate($config['ssnit_employee_pct']));
        $employer = self::percentOf($base, self::toRate($config['ssnit_employer_pct']));
        $tier2 = self::percentOf($base, self::toRate($config['tier2_pct']));
        $tier1 = ($employee + $employer) - $tier2;

        $taxable = max(0, $basic - $employee);
        $paye = $this->paye($taxable, $config['bands'] ?? []);

        return [
            'basic' => self::format($basic),
            'ssnit_base' => self::format($base),
            'ssnit_employee' => self::format($employee),
            'ssnit_employer' => self::format($employer),
            'tier1' => self::format($tier1),
            'tier2' => self::format($tier2),
            'taxable' => self::format($taxable),
            'paye' => self::format($paye),
            'net' => self::format($basic - $employee - $paye),
        ];
    }

    /** @param list<array{width: ?string, rate: string}> $bands */
    private function paye(int $taxable, array $bands): int
    {
        if ($taxable === 0) {
            return 0;
        }
        if ($bands === []) {
            throw new InvalidArgumentException('There are no PAYE bands to calculate with.');
        }

        $remaining = $taxable;
        $units = 0;   // pesewas x rate(ten-thousandths of a percent), summed exactly

        foreach ($bands as $band) {
            $width = ($band['width'] ?? null) === null || $band['width'] === '' ? null : self::toPesewas($band['width']);
            $slice = $width === null ? $remaining : min($remaining, $width);
            $units += $slice * self::toRate($band['rate']);
            $remaining -= $slice;

            if ($remaining === 0) {
                break;
            }
        }

        if ($remaining > 0) {
            throw new InvalidArgumentException('The PAYE bands end before the income does: the last band must be open-ended.');
        }

        return self::roundDiv($units, 1_000_000);
    }

    // ── exact money helpers (public: the settings validation and tests use them) ──────────────

    /** '3000.00' | '3000' | 3000.5 -> 300000 pesewas. Rejects more than 2 decimals. */
    public static function toPesewas(string|int|float $amount): int
    {
        $s = trim((string) $amount);
        if (! preg_match('/^(-)?(\d+)(?:\.(\d{1,2}))?$/', $s, $m)) {
            throw new InvalidArgumentException("'{$s}' is not a money amount with at most 2 decimals.");
        }

        $pesewas = ((int) $m[2]) * 100 + (int) str_pad($m[3] ?? '0', 2, '0');

        return $m[1] === '-' ? -$pesewas : $pesewas;
    }

    /** '5.5000' | '5.5' -> 55000 (ten-thousandths of a percent). Rejects more than 4 decimals. */
    public static function toRate(string|int|float $percent): int
    {
        $s = trim((string) $percent);
        if (! preg_match('/^(\d+)(?:\.(\d{1,4}))?$/', $s, $m)) {
            throw new InvalidArgumentException("'{$s}' is not a percentage with at most 4 decimals.");
        }

        return ((int) $m[1]) * 10_000 + (int) str_pad($m[2] ?? '0', 4, '0');
    }

    public static function format(int $pesewas): string
    {
        $sign = $pesewas < 0 ? '-' : '';
        $abs = abs($pesewas);

        return $sign . intdiv($abs, 100) . '.' . str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
    }

    /** $pesewas x $rate(ten-thousandths of a percent), rounded half up to a pesewa. */
    private static function percentOf(int $pesewas, int $rate): int
    {
        return self::roundDiv($pesewas * $rate, 1_000_000);
    }

    /** Integer division rounded half up (for non-negative numbers). */
    private static function roundDiv(int $numerator, int $divisor): int
    {
        return intdiv($numerator + intdiv($divisor, 2), $divisor);
    }
}
