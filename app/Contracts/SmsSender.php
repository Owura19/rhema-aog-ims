<?php

namespace App\Contracts;

use App\Services\Sms\SmsResult;

/**
 * Sends SMS messages. Bound in AppServiceProvider from config('sms.driver').
 * Drivers: 'log' (development), 'fake' (tests) and 'arkesel' (the real provider).
 */
interface SmsSender
{
    /**
     * Sends one message. Never throws for a delivery problem: the result says what happened.
     * (Callers that don't care, such as the login codes, may ignore it.)
     *
     * @param string $to normalised +233XXXXXXXXX
     */
    public function send(string $to, string $message): SmsResult;

    /**
     * False for drivers that never reach a real phone (the log driver, or Arkesel without a key).
     * Production refuses to "send" codes through such a driver (503 sms_unavailable).
     */
    public function deliversToRealPhones(): bool;
}
