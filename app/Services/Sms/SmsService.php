<?php

namespace App\Services\Sms;

use App\Jobs\SendSmsJob;
use App\Models\Member;
use App\Models\SmsLog;
use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use InvalidArgumentException;

/**
 * The one way to send a church text. (Login and password-reset codes do NOT come through here:
 * they use SmsCodeSender, which ignores a member's "Do not send SMS" choice.)
 *
 * queue() decides whether the member may be texted, writes one sms_logs row (queued, or skipped
 * with the reason) and puts a SendSmsJob on the queue.
 */
class SmsService
{
    public const SKIP_NO_MEMBER = 'no member';
    public const SKIP_OPTED_OUT = 'opted out';
    public const SKIP_NO_PHONE = 'no valid phone number';
    public const SKIP_FIXED_LINE = 'fixed line only';
    public const SKIP_SHARED = 'shared number';
    public const SKIP_NOT_CONFIGURED = 'sms provider not configured';

    public function __construct(private readonly SmsTemplates $templates) {}

    /**
     * @param string      $type      a key of config/sms_templates.php
     * @param Member|null $member    who the text is for (null is only sendable for type "test")
     * @param array       $data      values for the template; {name} defaults to the first name
     * @param string      $dedupeKey identifies the event, e.g. "tithe:123": a second call with the
     *                               same key returns the first row and sends nothing
     * @param Model|null  $related   the record the text is about
     * @param string|null $phone     the number for a test message without a member
     * @param bool        $sendNow   send in this request instead of queuing (sms:test only)
     */
    public function queue(
        string $type,
        ?Member $member,
        array $data,
        string $dedupeKey,
        ?Model $related = null,
        ?string $phone = null,
        bool $sendNow = false,
    ): SmsLog {
        if ($dedupeKey === '' || strlen($dedupeKey) > 191) {
            throw new InvalidArgumentException('An SMS needs a dedupe key of 1 to 191 characters.');
        }
        if ($phone !== null && ($type !== 'test' || $member !== null)) {
            throw new InvalidArgumentException('A number may only be given directly for a test message.');
        }

        if ($existing = SmsLog::where('dedupe_key', $dedupeKey)->first()) {
            return $existing;
        }

        if ($member) {
            // The stored name is not changed: render() only writes it in plain characters.
            $data += ['name' => $this->templates->clean((string) $member->first_name) ?: 'Member'];
        }
        $message = $this->templates->render($type, $data);

        [$number, $skip] = $this->recipient($type, $member, $phone);

        try {
            $log = SmsLog::create([
                'type'         => $type,
                'member_id'    => $member?->getKey(),
                'phone'        => $number,
                'message'      => $message,
                'segments'     => $this->templates->segments($message),
                'status'       => $skip === null ? SmsLog::QUEUED : SmsLog::SKIPPED,
                'skip_reason'  => $skip,
                'attempts'     => 0,
                'dedupe_key'   => $dedupeKey,
                'related_type' => $related?->getMorphClass(),
                'related_id'   => $related?->getKey(),
            ]);
        } catch (UniqueConstraintViolationException) {
            // Two requests at once: the other one wrote the row (and queued the job).
            return SmsLog::where('dedupe_key', $dedupeKey)->firstOrFail();
        }

        if ($log->status === SmsLog::QUEUED) {
            if ($sendNow) {
                SendSmsJob::dispatchSync($log->id);

                return $log->refresh();
            }

            // afterCommit: never send a receipt for a payment whose transaction is rolled back.
            SendSmsJob::dispatch($log->id)->afterCommit();
        }

        return $log;
    }

    /**
     * The first usable mobile number (phone, then alt_phone). Fixed lines (+2333…) can't get SMS.
     *
     * @param  list<?string> $candidates
     * @return array{0: ?string, 1: bool} the +233 number, and whether only a fixed line was found
     */
    public function pickNumber(array $candidates): array
    {
        $fixedLine = false;
        foreach ($candidates as $candidate) {
            $number = PhoneNumber::normalise($candidate);
            if ($number === null) {
                continue;
            }
            if (str_starts_with($number, '+2333')) {
                $fixedLine = true;
                continue;
            }

            return [$number, false];
        }

        return [null, $fixedLine];
    }

    /**
     * @return array{0: ?string, 1: ?string} the number as 233XXXXXXXXX (when one was found) and
     *                                       why it must not be texted (null = send)
     */
    private function recipient(string $type, ?Member $member, ?string $phone): array
    {
        if (! $member && $phone === null) {
            return [null, self::SKIP_NO_MEMBER];
        }

        // Read the choice from the database: the caller's copy of the member may be old.
        $optedOut = $member && Member::withTrashed()->whereKey($member->getKey())->value('sms_opt_out');

        [$number, $fixedLine] = $this->pickNumber($member ? [$member->phone, $member->alt_phone] : [$phone]);
        $sendTo = $number === null ? null : ltrim($number, '+');

        return match (true) {
            (bool) $optedOut => [$sendTo, self::SKIP_OPTED_OUT],
            $number === null => [null, $fixedLine ? self::SKIP_FIXED_LINE : self::SKIP_NO_PHONE],
            $member !== null
                && $this->templates->isMoney($type)
                && config('sms.skip_shared_numbers')
                && $this->isShared($number, $member) => [$sendTo, self::SKIP_SHARED],
            default => [$sendTo, null],
        };
    }

    /** Is this number also recorded (in either phone field) for another current member? */
    private function isShared(string $number, Member $member): bool
    {
        // Narrow in SQL on the last nine digits with separators removed, then compare properly.
        $digits = '%' . substr($number, -9) . '%';
        $stripped = fn (string $column) => "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE({$column}, ' ', ''), '-', ''), '.', ''), '(', ''), ')', ''), CHAR(9), '')";

        return Member::query()
            ->whereKeyNot($member->getKey())
            ->where(fn ($q) => $q
                ->whereRaw($stripped('phone') . ' LIKE ?', [$digits])
                ->orWhereRaw($stripped('alt_phone') . ' LIKE ?', [$digits]))
            ->get(['id', 'phone', 'alt_phone'])
            ->contains(fn (Member $other) => PhoneNumber::normalise($other->phone) === $number
                || PhoneNumber::normalise($other->alt_phone) === $number);
    }
}
