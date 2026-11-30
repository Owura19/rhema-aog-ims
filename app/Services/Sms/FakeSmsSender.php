<?php

namespace App\Services\Sms;

use App\Contracts\SmsSender;

/**
 * Test driver: records messages in memory so tests can read the code that was
 * "sent". Behaves like a delivering driver so the production guard doesn't trip.
 */
class FakeSmsSender implements SmsSender
{
    /** @var list<array{to: string, message: string}> every attempt, in order */
    public array $messages = [];

    /** @var list<SmsResult> results to return next (then "sent") */
    public array $results = [];

    public function send(string $to, string $message): SmsResult
    {
        $this->messages[] = ['to' => $to, 'message' => $message];

        return array_shift($this->results) ?? SmsResult::sent('fake-' . count($this->messages));
    }

    public function deliversToRealPhones(): bool
    {
        return true;
    }

    /** @return list<string> */
    public function messagesTo(string $to): array
    {
        return array_values(array_map(
            fn (array $m) => $m['message'],
            array_filter($this->messages, fn (array $m) => $m['to'] === $to),
        ));
    }

    public function lastMessageTo(string $to): ?string
    {
        $messages = $this->messagesTo($to);

        return $messages === [] ? null : end($messages);
    }
}
