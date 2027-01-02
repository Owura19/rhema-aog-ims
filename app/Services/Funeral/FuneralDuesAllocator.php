<?php

namespace App\Services\Funeral;

use DateTimeImmutable;

/**
 * How an amount of dues money is split across months. PURE: no database, no clock, no framework. The rates, the member's
 * month states, the amount and "today" all come in as arguments; nothing is read or written anywhere.
 *
 * The rule (money is whole pesewas, never a float):
 *  - the amount fills the OLDEST month with room first, each by its shortfall (its rate minus what live rows already hold);
 *  - then the months after it: this month, then advance months, up to this month + 12;
 *  - the last line may be a part-payment, which simply leaves that month short;
 *  - a month's live rows (imported and recorded, completed) never end above that month's rate;
 *  - a withdrawn member can only pay up to the withdrawal month;
 *  - an amount above what fits is refused, and the message says the most that can be recorded.
 *
 * Because every month is filled in date order and each month is used once, this gives one row per receipt and month.
 */
final class FuneralDuesAllocator
{
    public const METHODS = ['CASH', 'MOBILE_MONEY', 'BANK_TRANSFER'];

    public const MONTHS_AHEAD = 12;

    public const BACKDATE_DAYS = 60;

    /** Whole cedis beyond this many digits are "too large" without ever becoming an int. */
    private const MAX_CEDI_DIGITS = 9;

    /**
     * @param array{start: ?string, withdrawal_month?: ?string, paid: array<string,int>, rate: callable(string): int} $member
     *        start: dues_start (YYYY-MM); withdrawal_month: YYYY-MM or null; paid: pesewas held per period by live rows;
     *        rate: the monthly dues in pesewas for a period
     * @param string $today YYYY-MM-DD
     * @return array{ok: bool, error: ?string, cents: ?int, lines: list<array>, allocated: int, first: ?string, last: ?string, max_cents: int, max_through: ?string}
     */
    public function allocate(array $member, string $amount, string $today): array
    {
        $rooms = $this->rooms($member, substr($today, 0, 7));
        $max = array_sum(array_column($rooms, 'room'));
        $through = null;
        foreach ($rooms as $r) {
            if ($r['room'] > 0) {
                $through = $r['period'];
            }
        }
        $windowEnd = $rooms === [] ? null : end($rooms)['period'];

        $result = ['ok' => false, 'error' => null, 'cents' => null, 'lines' => [], 'allocated' => 0, 'first' => null, 'last' => null, 'max_cents' => $max, 'max_through' => $through];

        if (! self::validMonth($member['start'] ?? null)) {
            return ['error' => 'This member has no valid dues start month, so dues cannot be split across months.'] + $result;
        }

        $parsed = self::parseAmount($amount);
        if ($parsed['error'] !== null && ! $parsed['too_large']) {
            return ['error' => $parsed['error']] + $result;
        }
        if ($max === 0) {
            return ['error' => 'Nothing can be recorded: every month through '.($windowEnd ? self::label($windowEnd) : 'the last month in reach').' is already paid in full.'] + $result;
        }
        if ($parsed['too_large'] || $parsed['cents'] > $max) {
            return ['error' => 'That is more than can be recorded for this member. The most is GH₵ '.self::money($max).', which pays up to '.self::label((string) $through).'.'] + $result;
        }

        $cents = $parsed['cents'];
        $left = $cents;
        $lines = [];
        $current = substr($today, 0, 7);
        foreach ($rooms as $r) {
            if ($left === 0) {
                break;
            }
            if ($r['room'] === 0) {
                continue;
            }
            $pay = min($left, $r['room']);
            $left -= $pay;
            $lines[] = [
                'period' => $r['period'],
                'kind' => $r['period'] < $current ? 'arrears' : ($r['period'] === $current ? 'current' : 'advance'),
                'rate_cents' => $r['rate'], 'paid_cents' => $r['paid'], 'pay_cents' => $pay, 'after_cents' => $r['paid'] + $pay,
                'completes' => $r['paid'] + $pay >= $r['rate'], 'part' => $pay < $r['room'],
            ];
        }

        return [
            'ok' => true, 'cents' => $cents, 'lines' => $lines, 'allocated' => $cents - $left,
            'first' => $lines[0]['period'], 'last' => end($lines)['period'],
        ] + $result;
    }

    /**
     * Amount typed by a person: a positive number with at most two decimals. Never a float; never an overflow.
     *
     * @return array{cents: ?int, error: ?string, too_large: bool}
     */
    public static function parseAmount(string $input): array
    {
        $input = trim($input);
        if ($input === '') {
            return ['cents' => null, 'error' => 'Enter an amount.', 'too_large' => false];
        }
        if (preg_match('/^-\s*[0-9]/', $input) === 1) {
            return ['cents' => null, 'error' => 'The amount must be more than zero.', 'too_large' => false];
        }
        if (preg_match('/^([0-9]+)(?:\.([0-9]+))?$/', $input, $m) !== 1) {
            return ['cents' => null, 'error' => 'Enter the amount as a number like 25 or 25.50.', 'too_large' => false];
        }
        $fraction = $m[2] ?? '';
        if (strlen($fraction) > 2) {
            return ['cents' => null, 'error' => 'Use at most two decimal places (pesewas).', 'too_large' => false];
        }
        $whole = ltrim($m[1], '0');
        if (strlen($whole) > self::MAX_CEDI_DIGITS) {
            return ['cents' => null, 'error' => 'That amount is too large.', 'too_large' => true];
        }
        $cents = ($whole === '' ? 0 : (int) $whole) * 100 + (int) str_pad($fraction, 2, '0');
        if ($cents <= 0) {
            return ['cents' => null, 'error' => 'The amount must be more than zero.', 'too_large' => false];
        }

        return ['cents' => $cents, 'error' => null, 'too_large' => false];
    }

    /**
     * The payment date: a real date, not in the future, not before the cut-over, and at most 60 days back unless the
     * person may back-date further (manage funeral). Nobody goes before the cut-over.
     *
     * @return ?string the reason it is refused, or null when it is fine
     */
    public static function checkDate(string $date, string $today, string $cutover, bool $canBackdate): ?string
    {
        $day = self::day($date);
        if ($day === null) {
            return 'Enter the payment date as a real date, like 2027-01-31.';
        }
        $now = self::day($today) ?? throw new \InvalidArgumentException('today must be YYYY-MM-DD');
        $from = self::day($cutover) ?? throw new \InvalidArgumentException('cutover must be YYYY-MM-DD');

        if ($day > $now) {
            return 'The payment date cannot be in the future.';
        }
        if ($day < $from) {
            return 'Payments can only be recorded from '.$from->format('j M Y').'.';
        }
        if (! $canBackdate && $day < $now->modify('-'.self::BACKDATE_DAYS.' days')) {
            return 'The payment date cannot be more than '.self::BACKDATE_DAYS.' days ago.';
        }

        return null;
    }

    public static function checkMethod(string $method): ?string
    {
        return in_array($method, self::METHODS, true) ? null : 'Choose how it was paid: cash, mobile money or bank transfer.';
    }

    public static function money(int $pesewas): string
    {
        return number_format(intdiv($pesewas, 100)).'.'.str_pad((string) ($pesewas % 100), 2, '0', STR_PAD_LEFT);
    }

    public static function label(string $period): string
    {
        return (new DateTimeImmutable($period.'-01'))->format('M Y');
    }

    /**
     * Every month from the start month to the last payable one, with the room left in it.
     *
     * @return list<array{period: string, rate: int, paid: int, room: int}>
     */
    private function rooms(array $member, string $current): array
    {
        $start = $member['start'] ?? null;
        if (! self::validMonth($start)) {
            return [];
        }
        $last = self::addMonths($current, self::MONTHS_AHEAD);
        $withdrawal = $member['withdrawal_month'] ?? null;
        if (self::validMonth($withdrawal) && $withdrawal < $last) {
            $last = $withdrawal;
        }

        $rooms = [];
        for ($p = $start; $p <= $last; $p = self::addMonths($p, 1)) {
            $rate = ($member['rate'])($p);
            $paid = (int) ($member['paid'][$p] ?? 0);
            $rooms[] = ['period' => $p, 'rate' => $rate, 'paid' => $paid, 'room' => max(0, $rate - $paid)];
        }

        return $rooms;
    }

    private static function validMonth(?string $value): bool
    {
        return $value !== null && preg_match('/^[0-9]{4}-(0[1-9]|1[0-2])$/', $value) === 1;
    }

    private static function addMonths(string $period, int $n): string
    {
        $index = ((int) substr($period, 0, 4)) * 12 + ((int) substr($period, 5, 2)) - 1 + $n;

        return sprintf('%04d-%02d', intdiv($index, 12), $index % 12 + 1);
    }

    private static function day(string $date): ?DateTimeImmutable
    {
        if (preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $date) !== 1) {
            return null;
        }
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        return $day !== false && $day->format('Y-m-d') === $date ? $day : null;
    }
}
