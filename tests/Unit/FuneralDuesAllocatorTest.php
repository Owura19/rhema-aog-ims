<?php

namespace Tests\Unit;

use App\Services\Funeral\FuneralDuesAllocator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The dues allocator is pure: no database, no clock, no framework. Rates, the member's month states, the amount and
 * "today" all come in as arguments. Money is whole pesewas.
 *
 * The rule: the amount fills the oldest unpaid month first (each by its shortfall), then the months after it
 * (this month, then advance months) up to this month + 12; the last line may be a part-payment; a month's live rows
 * never exceed that month's rate; a withdrawn member can only pay up to the withdrawal month.
 */
class FuneralDuesAllocatorTest extends TestCase
{
    private const TODAY = '2027-01-15';

    private function rate(string $period): int
    {
        return $period >= '2024-01' ? 1000 : 500;   // GHS 5 before 2024-01, GHS 10 from then
    }

    /** @param array<string,int> $paid */
    private function member(?string $start, array $paid = [], ?string $withdrawalMonth = null): array
    {
        return ['start' => $start, 'withdrawal_month' => $withdrawalMonth, 'paid' => $paid, 'rate' => fn (string $p) => $this->rate($p)];
    }

    private function split(array $member, string $amount, string $today = self::TODAY): array
    {
        return (new FuneralDuesAllocator())->allocate($member, $amount, $today);
    }

    private function pays(array $result): array
    {
        return array_column($result['lines'], 'pay_cents', 'period');
    }

    // ── oldest first, shorts, advance ───────────────────────────────────────

    public function test_the_oldest_unpaid_month_is_filled_first(): void
    {
        $r = $this->split($this->member('2026-10'), '25.00');

        $this->assertTrue($r['ok'], (string) $r['error']);
        $this->assertSame(['2026-10' => 1000, '2026-11' => 1000, '2026-12' => 500], $this->pays($r));
        $this->assertSame(2500, $r['allocated']);
        $this->assertSame(['arrears', 'arrears', 'arrears'], array_column($r['lines'], 'kind'));
    }

    public function test_the_last_line_can_be_a_part_payment(): void
    {
        $r = $this->split($this->member('2026-10'), '25.00');

        $last = end($r['lines']);
        $this->assertTrue($last['part']);
        $this->assertFalse($last['completes']);
        $this->assertSame([0, 500, 500, 1000], [$last['paid_cents'], $last['pay_cents'], $last['after_cents'], $last['rate_cents']]);
        $this->assertFalse($r['lines'][0]['part']);
        $this->assertTrue($r['lines'][0]['completes']);
    }

    public function test_paid_months_are_skipped_and_a_short_month_is_topped_up_by_its_shortfall_only(): void
    {
        $r = $this->split($this->member('2026-10', ['2026-10' => 1000, '2026-11' => 400]), '16.00');

        $this->assertSame(['2026-11' => 600, '2026-12' => 1000], $this->pays($r));
        $this->assertSame(1000, $r['lines'][0]['after_cents']);   // Nov: 4.00 + 6.00 = its rate
        $this->assertTrue($r['lines'][0]['completes']);
        $this->assertSame(400, $r['lines'][0]['paid_cents']);
    }

    public function test_after_the_arrears_come_this_month_then_advance_months(): void
    {
        $paid = ['2026-10' => 1000, '2026-11' => 1000, '2026-12' => 1000];
        $r = $this->split($this->member('2026-10', $paid), '25.00');

        $this->assertSame(['2027-01' => 1000, '2027-02' => 1000, '2027-03' => 500], $this->pays($r));
        $this->assertSame(['current', 'advance', 'advance'], array_column($r['lines'], 'kind'));
        $this->assertSame('2027-01', $r['first']);
        $this->assertSame('2027-03', $r['last']);
    }

    public function test_a_remainder_becomes_a_part_payment_of_the_next_month(): void
    {
        $r = $this->split($this->member('2026-12'), '10.01');

        $this->assertSame(['2026-12' => 1000, '2027-01' => 1], $this->pays($r));
        $this->assertTrue($r['lines'][1]['part']);
        $this->assertSame(1, $r['lines'][1]['after_cents']);
    }

    public function test_a_top_up_to_a_part_paid_month_only_adds_what_is_missing(): void
    {
        $r = $this->split($this->member('2026-12', ['2026-12' => 1000, '2027-01' => 400]), '6.00');

        $this->assertSame(['2027-01' => 600], $this->pays($r));
        $this->assertTrue($r['lines'][0]['completes']);
        $this->assertSame('current', $r['lines'][0]['kind']);
    }

    public function test_a_part_paid_advance_month_is_topped_up_before_later_months(): void
    {
        $paid = ['2026-12' => 1000, '2027-01' => 1000, '2027-02' => 300];
        $r = $this->split($this->member('2026-12', $paid), '12.00');

        $this->assertSame(['2027-02' => 700, '2027-03' => 500], $this->pays($r));
    }

    public function test_a_gap_after_paid_months_is_filled_before_anything_later(): void
    {
        $paid = ['2026-12' => 1000, '2027-01' => 1000, '2027-03' => 1000];       // February was skipped
        $r = $this->split($this->member('2026-12', $paid), '20.00');

        $this->assertSame(['2027-02' => 1000, '2027-04' => 1000], $this->pays($r));
    }

    public function test_an_overpaid_month_has_no_room(): void
    {
        $r = $this->split($this->member('2026-12', ['2026-12' => 2500]), '10.00');

        $this->assertSame(['2027-01' => 1000], $this->pays($r));
    }

    public function test_months_before_the_start_month_are_never_used(): void
    {
        $r = $this->split($this->member('2027-01'), '5.00');

        $this->assertSame(['2027-01' => 500], $this->pays($r));
    }

    public function test_a_month_never_appears_twice_and_lines_run_oldest_to_newest(): void
    {
        $r = $this->split($this->member('2026-01', ['2026-03' => 400]), '200.00');

        $periods = array_column($r['lines'], 'period');
        $this->assertSame($periods, array_values(array_unique($periods)));
        $sorted = $periods;
        sort($sorted);
        $this->assertSame($sorted, $periods);
    }

    public function test_every_amount_is_allocated_exactly_with_no_rounding(): void
    {
        $member = $this->member('2025-11', ['2026-02' => 250, '2026-06' => 999]);
        $max = $this->split($member, '1')['max_cents'];

        for ($cents = 1; $cents <= $max; $cents += 37) {
            $r = $this->split($member, intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT));
            $this->assertTrue($r['ok'], "{$cents}: ".$r['error']);
            $this->assertSame($cents, array_sum(array_column($r['lines'], 'pay_cents')), (string) $cents);
            foreach ($r['lines'] as $line) {
                $this->assertGreaterThan(0, $line['pay_cents']);
                $this->assertLessThanOrEqual($line['rate_cents'], $line['after_cents']);
            }
        }
    }

    // ── the rate change ─────────────────────────────────────────────────────

    public function test_the_rate_in_force_each_month_is_used_across_the_2024_change(): void
    {
        $r = $this->split($this->member('2023-11'), '20.00', '2024-02-10');

        $this->assertSame(['2023-11' => 500, '2023-12' => 500, '2024-01' => 1000], $this->pays($r));
        $this->assertSame([500, 500, 1000], array_column($r['lines'], 'rate_cents'));
    }

    public function test_the_month_after_the_change_takes_the_new_rate_for_a_remainder(): void
    {
        $r = $this->split($this->member('2023-11'), '27.00', '2024-02-10');

        $this->assertSame(['2023-11' => 500, '2023-12' => 500, '2024-01' => 1000, '2024-02' => 700], $this->pays($r));
        $this->assertSame('current', $r['lines'][3]['kind']);
        $this->assertTrue($r['lines'][3]['part']);
    }

    // ── the 12-month limit ──────────────────────────────────────────────────

    public function test_the_last_payable_month_is_this_month_plus_12_and_more_is_refused_with_the_maximum(): void
    {
        $member = $this->member('2026-12');        // Dec 2026 ... Jan 2028 = 14 months = 140.00

        $ok = $this->split($member, '140.00');
        $this->assertTrue($ok['ok'], (string) $ok['error']);
        $this->assertSame('2028-01', $ok['last']);
        $this->assertSame(14000, $ok['max_cents']);

        $over = $this->split($member, '140.01');
        $this->assertFalse($over['ok']);
        $this->assertSame([], $over['lines']);
        $this->assertSame('That is more than can be recorded for this member. The most is GH₵ 140.00, which pays up to Jan 2028.', $over['error']);
    }

    public function test_the_maximum_follows_what_is_already_paid(): void
    {
        $paid = ['2026-12' => 1000, '2027-01' => 1000, '2027-02' => 500];
        $r = $this->split($this->member('2026-12', $paid), '500.00');

        $this->assertFalse($r['ok']);
        $this->assertSame(500 + 11 * 1000, $r['max_cents']);    // Feb top-up 5.00 plus Mar 2027 to Jan 2028
        $this->assertStringContainsString('The most is GH₵ 115.00', $r['error']);
    }

    public function test_when_every_month_in_reach_is_paid_nothing_can_be_recorded(): void
    {
        $paid = [];
        for ($p = '2026-12'; $p <= '2028-01'; $p = date('Y-m', strtotime($p.'-01 +1 month'))) {
            $paid[$p] = 1000;
        }
        $r = $this->split($this->member('2026-12', $paid), '1.00');

        $this->assertFalse($r['ok']);
        $this->assertSame(0, $r['max_cents']);
        $this->assertSame('Nothing can be recorded: every month through Jan 2028 is already paid in full.', $r['error']);
    }

    public function test_a_start_month_beyond_the_reach_leaves_nothing_to_pay(): void
    {
        $r = $this->split($this->member('2029-01'), '1.00');

        $this->assertFalse($r['ok']);
        $this->assertSame(0, $r['max_cents']);
    }

    // ── withdrawn members ───────────────────────────────────────────────────

    public function test_a_withdrawn_member_can_only_pay_up_to_the_withdrawal_month(): void
    {
        $member = $this->member('2026-09', ['2026-09' => 1000], '2026-11');     // Oct and Nov 2026 unpaid

        $ok = $this->split($member, '20.00');
        $this->assertSame(['2026-10' => 1000, '2026-11' => 1000], $this->pays($ok));

        $over = $this->split($member, '20.01');
        $this->assertFalse($over['ok']);
        $this->assertSame('That is more than can be recorded for this member. The most is GH₵ 20.00, which pays up to Nov 2026.', $over['error']);
    }

    public function test_a_member_who_withdrew_and_is_paid_up_has_nothing_to_record(): void
    {
        $r = $this->split($this->member('2026-09', ['2026-09' => 1000, '2026-10' => 1000], '2026-10'), '10.00');

        $this->assertFalse($r['ok']);
        $this->assertSame('Nothing can be recorded: every month through Oct 2026 is already paid in full.', $r['error']);
    }

    public function test_a_withdrawal_next_month_still_allows_this_month_and_the_next(): void
    {
        $member = $this->member('2026-12', ['2026-12' => 1000], '2027-02');

        $r = $this->split($member, '50.00');

        $this->assertFalse($r['ok']);
        $this->assertSame(2000, $r['max_cents']);             // Jan and Feb 2027 only
        $this->assertSame(['2027-01' => 1000, '2027-02' => 1000], $this->pays($this->split($member, '20.00')));
    }

    public function test_a_withdrawal_far_ahead_is_still_capped_at_12_months(): void
    {
        $r = $this->split($this->member('2026-12', [], '2031-06'), '1000.00');

        $this->assertFalse($r['ok']);
        $this->assertSame(14000, $r['max_cents']);
    }

    // ── the amount ──────────────────────────────────────────────────────────

    #[DataProvider('badAmounts')]
    public function test_bad_amounts_are_refused_with_a_reason_and_allocate_nothing(string $input, string $message): void
    {
        $r = $this->split($this->member('2026-10'), $input);

        $this->assertFalse($r['ok']);
        $this->assertSame([], $r['lines']);
        $this->assertNull($r['cents']);
        $this->assertStringContainsString($message, (string) $r['error'], $input);
    }

    public static function badAmounts(): array
    {
        return [
            'zero' => ['0', 'more than zero'],
            'zero with decimals' => ['0.00', 'more than zero'],
            'zero one decimal' => ['0.0', 'more than zero'],
            'zeros' => ['000.00', 'more than zero'],
            'negative' => ['-5', 'more than zero'],
            'negative pesewas' => ['-0.01', 'more than zero'],
            'three decimals' => ['10.001', 'two decimal'],
            'many decimals' => ['1.23456789', 'two decimal'],
            'trailing zero decimals' => ['10.100', 'two decimal'],
            'empty' => ['', 'Enter an amount'],
            'spaces' => ['   ', 'Enter an amount'],
            'words' => ['abc', 'like 25 or 25.50'],
            'exponent' => ['1e3', 'like 25 or 25.50'],
            'comma' => ['10,50', 'like 25 or 25.50'],
            'currency sign' => ['$5', 'like 25 or 25.50'],
            'hex' => ['0x10', 'like 25 or 25.50'],
            'bare point' => ['.5', 'like 25 or 25.50'],
            'trailing point' => ['10.', 'like 25 or 25.50'],
            'two points' => ['1.2.3', 'like 25 or 25.50'],
            'plus sign' => ['+5', 'like 25 or 25.50'],
            'sql' => ["5'; drop table x;--", 'like 25 or 25.50'],
            'unicode digits' => ['５', 'like 25 or 25.50'],
        ];
    }

    #[DataProvider('hugeAmounts')]
    public function test_huge_amounts_are_refused_with_the_maximum_and_never_overflow(string $input): void
    {
        $r = $this->split($this->member('2026-10'), $input);

        $this->assertFalse($r['ok']);
        $this->assertSame([], $r['lines']);
        $this->assertStringContainsString('The most is GH₵ 160.00', (string) $r['error']);    // Oct 2026 to Jan 2028 = 16 months
    }

    public static function hugeAmounts(): array
    {
        return [
            'just over' => ['160.01'],
            'a million' => ['1000000'],
            'nine digits' => ['999999999.99'],
            'ten digits' => ['1000000000'],
            'max int' => ['9223372036854775807'],
            'past max int' => ['9223372036854775808'],
            'far past' => ['99999999999999999999999999999'],
            'far past with pesewas' => ['99999999999999999999999999999.99'],
        ];
    }

    public function test_good_amounts_are_accepted_in_every_usual_shape(): void
    {
        foreach (['25' => 2500, '25.5' => 2550, '25.50' => 2550, ' 25.50 ' => 2550, '025.50' => 2550, '0.01' => 1, '0.10' => 10, '100' => 10000] as $input => $cents) {
            $this->assertSame($cents, $this->split($this->member('2026-10'), (string) $input)['cents'], (string) $input);
        }
    }

    public function test_parse_amount_on_its_own(): void
    {
        $this->assertSame(['cents' => 1234, 'error' => null, 'too_large' => false], FuneralDuesAllocator::parseAmount('12.34'));
        $this->assertTrue(FuneralDuesAllocator::parseAmount('9999999999')['too_large']);
        $this->assertNull(FuneralDuesAllocator::parseAmount('9999999999')['cents']);
        $this->assertSame(99999999999, FuneralDuesAllocator::parseAmount('999999999.99')['cents']);
    }

    // ── a member with no usable start month ─────────────────────────────────

    public function test_no_start_month_means_nothing_can_be_allocated(): void
    {
        foreach ([null, '', '2026-13', 'soon', '2026-1'] as $start) {
            $r = $this->split($this->member($start), '10.00');

            $this->assertFalse($r['ok'], (string) $start);
            $this->assertSame([], $r['lines']);
            $this->assertStringContainsString('start month', (string) $r['error']);
        }
    }

    public function test_it_is_pure_the_same_inputs_give_the_same_answer_and_nothing_is_changed(): void
    {
        $member = $this->member('2026-10', ['2026-10' => 400]);
        $copy = $member;

        $a = $this->split($member, '33.33');
        $b = $this->split($member, '33.33');

        $this->assertSame($a, $b);
        $this->assertSame($copy['paid'], $member['paid']);
    }

    // ── the payment date ────────────────────────────────────────────────────

    public function test_payment_date_rules(): void
    {
        $check = fn (string $date, bool $back = false, string $today = '2027-04-01') => FuneralDuesAllocator::checkDate($date, $today, '2027-01-01', $back);

        $this->assertNull($check('2027-04-01'));                                  // today
        $this->assertNull($check('2027-01-31'));                                  // exactly 60 days back
        $this->assertStringContainsString('60 days', (string) $check('2027-01-30'));    // 61 days back
        $this->assertNull($check('2027-01-30', true));                            // a manager may go further back
        $this->assertNull($check('2027-01-01', true));                            // the cut-over day itself
        $this->assertStringContainsString('1 Jan 2027', (string) $check('2026-12-31', true));      // nobody goes before the cut-over
        $this->assertStringContainsString('1 Jan 2027', (string) $check('2026-12-31'));
        $this->assertStringContainsString('future', (string) $check('2027-04-02'));
        $this->assertStringContainsString('future', (string) $check('2027-04-02', true));
        foreach (['', 'soon', '2027-02-30', '2027-13-01', '27-01-01', '2027/01/05', '2027-1-5'] as $bad) {
            $this->assertStringContainsString('real date', (string) $check($bad), $bad);
        }
    }

    public function test_the_60_day_limit_counts_from_the_day_given_as_today(): void
    {
        $this->assertNull(FuneralDuesAllocator::checkDate('2027-01-05', '2027-03-06', '2027-01-01', false));       // 60 days
        $this->assertNotNull(FuneralDuesAllocator::checkDate('2027-01-05', '2027-03-07', '2027-01-01', false));    // 61 days
    }

    // ── the method ──────────────────────────────────────────────────────────

    public function test_payment_methods(): void
    {
        foreach (['CASH', 'MOBILE_MONEY', 'BANK_TRANSFER'] as $m) {
            $this->assertNull(FuneralDuesAllocator::checkMethod($m));
        }
        foreach (['', 'cash', 'CHEQUE', 'CASH ', 'MOMO'] as $m) {
            $this->assertNotNull(FuneralDuesAllocator::checkMethod($m), $m);
        }
    }
}
