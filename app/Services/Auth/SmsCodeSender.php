<?php

namespace App\Services\Auth;

use App\Contracts\SmsSender;
use App\Support\Api\ApiError;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Sends verification codes by SMS, behind three guards:
 *  - production with a driver that reaches no phone (log) → 503 sms_unavailable
 *  - a code could not be sent a moment ago → 503 sms_unavailable for EVERYONE for a few minutes
 *  - per-phone caps shared by activation and password reset: 3 per hour, 10 per 24 hours.
 *    Counted for EVERY well-formed request, member or not, so the caps reveal nothing.
 *
 * A code that can't be sent is reported (503 sms_unavailable), never claimed as sent. Only numbers
 * that are due a code are ever sent to, so that error could hint that a number belongs to a member.
 * The pause limits this: once one send fails, every number gets the identical answer, without any
 * send being tried. What remains: the ONE request that discovers the failure can differ from the
 * answer an unknown number would have got.
 */
class SmsCodeSender
{
    public const HOURLY_LIMIT = 3;
    public const DAILY_LIMIT  = 10;

    private const PAUSE_KEY = 'sms-codes-paused';

    public function __construct(private SmsSender $sms)
    {
    }

    /** null = go ahead (and this attempt is counted); otherwise the error response to return. */
    public function guard(string $phone): ?JsonResponse
    {
        if (app()->isProduction() && ! $this->sms->deliversToRealPhones()) {
            return ApiError::response(
                'sms_unavailable',
                'Text messages are not available right now. Please try again later or contact the church office.',
                503,
            );
        }

        // Before the caps: a request turned away here uses up none of the number's allowance.
        if (Cache::has(self::PAUSE_KEY)) {
            return $this->couldNotSend();
        }

        $caps = [
            ['sms-hour:' . $phone, self::HOURLY_LIMIT, 3600],
            ['sms-day:' . $phone, self::DAILY_LIMIT, 86400],
        ];

        foreach ($caps as [$key, $max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $retryAfter = RateLimiter::availableIn($key);

                return ApiError::response(
                    'too_many_requests',
                    'Too many codes requested for this number. Please try again later.',
                    429,
                    null,
                    ['Retry-After' => $retryAfter],
                    ['retry_after' => $retryAfter],
                );
            }
        }

        foreach ($caps as [$key, , $decaySeconds]) {
            RateLimiter::hit($key, $decaySeconds);
        }

        return null;
    }

    /**
     * null = the provider accepted the code; otherwise the error response to return. A rejection
     * and an unclear answer (timeout) both count as "could not be sent".
     */
    public function sendCode(string $phone, string $code): ?JsonResponse
    {
        $minutes = VerificationCodes::CODE_TTL_MINUTES;

        $result = $this->sms->send($phone, "Your Rhema AoG code is {$code}. It expires in {$minutes} minutes. Never share it.");

        if ($result->wasSent()) {
            return null;
        }

        Cache::put(self::PAUSE_KEY, true, (int) config('sms.code_failure_pause_seconds'));

        return $this->couldNotSend();
    }

    /**
     * Identical whether this request tried to send or was turned away by the pause (no
     * retry_after: a full or part wait would tell the two apart).
     */
    private function couldNotSend(): JsonResponse
    {
        return ApiError::response(
            'sms_unavailable',
            'We could not send the code. Please try again in a few minutes or contact the church office.',
            503,
        );
    }
}
