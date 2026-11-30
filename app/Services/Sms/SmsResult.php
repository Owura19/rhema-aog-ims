<?php

namespace App\Services\Sms;

/**
 * What happened to one send:
 *   sent     the provider accepted it.
 *   failed   it was clearly NOT accepted (rejected, or the request never reached the provider).
 *            Safe to try again.
 *   unknown  we can't tell (timeout, broken answer, server error): it may have gone out, so it is
 *            never sent again.
 */
final class SmsResult
{
    public const SENT = 'sent';
    public const FAILED = 'failed';
    public const UNKNOWN = 'unknown';

    private function __construct(
        public readonly string $status,
        public readonly ?string $messageId = null,
        public readonly ?string $error = null,
    ) {}

    public static function sent(?string $messageId = null): self
    {
        return new self(self::SENT, $messageId);
    }

    public static function failed(string $error): self
    {
        return new self(self::FAILED, null, $error);
    }

    public static function unknown(string $error): self
    {
        return new self(self::UNKNOWN, null, $error);
    }

    public function wasSent(): bool
    {
        return $this->status === self::SENT;
    }
}
