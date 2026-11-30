<?php

namespace App\Services\Sms;

use App\Contracts\SmsSender;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Arkesel SMS API v2: POST https://sms.arkesel.com/api/v2/sms/send, header "api-key",
 * JSON {sender, message, recipients: ["233XXXXXXXXX"]}.
 *
 * The result is deliberately cautious, because a wrong "failed" could text someone twice:
 *   sent     HTTP 2xx whose body says status "success"
 *   failed   the provider clearly refused (4xx, or status other than success), asked us to come back
 *            (429, 503), or the request never got there (DNS, refused connection, TLS)
 *   unknown  timeout, other connection breaks, other 5xx, or an answer we can't read
 *
 * The API key is only ever put in the request header: it is stripped from every error text, and
 * nothing here logs numbers or message bodies.
 */
class ArkeselSmsSender implements SmsSender
{
    public const MAX_SENDER_LENGTH = 11;

    /** cURL errors that mean the request was never delivered: 5/6 DNS, 7 refused, 35/60 TLS. */
    private const NEVER_REACHED = [5, 6, 7, 35, 60];

    public function __construct(
        private readonly ?string $apiKey,
        private readonly string $senderId,
        private readonly string $url,
        private readonly int $timeout = 15,
    ) {}

    public function deliversToRealPhones(): bool
    {
        return filled($this->apiKey);
    }

    public function send(string $to, string $message): SmsResult
    {
        if (blank($this->apiKey)) {
            return $this->failure(SmsResult::failed('Arkesel is not configured: ARKESEL_API_KEY is empty.'));
        }
        if (blank($this->senderId) || mb_strlen($this->senderId) > self::MAX_SENDER_LENGTH) {
            return $this->failure(SmsResult::failed('The sender name (SMS_SENDER_ID) must be 1 to ' . self::MAX_SENDER_LENGTH . ' characters.'));
        }

        try {
            $response = Http::withHeaders(['api-key' => $this->apiKey])
                ->acceptJson()
                ->asJson()
                ->connectTimeout(min(10, $this->timeout))
                ->timeout($this->timeout)
                ->withoutRedirecting()   // a redirect could turn the POST into something else
                ->post($this->url, [
                    'sender'     => $this->senderId,
                    'message'    => $message,
                    'recipients' => [ltrim($to, '+')],
                ]);

            return $this->read($response);
        } catch (ConnectionException $e) {
            $code = preg_match('/cURL error (\d+)/', $e->getMessage(), $m) ? (int) $m[1] : null;
            $text = 'Could not reach Arkesel' . ($code ? " (cURL error {$code})" : '') . '.';

            return $this->failure(in_array($code, self::NEVER_REACHED, true)
                ? SmsResult::failed($text)
                : SmsResult::unknown('No clear answer from Arkesel' . ($code ? " (cURL error {$code})" : '') . ': it may or may not have been sent.'));
        } catch (Throwable $e) {
            return $this->failure(SmsResult::unknown('Unexpected error while sending (' . class_basename($e) . ').'));
        }
    }

    private function read(Response $response): SmsResult
    {
        $status = $response->status();
        $body = $response->json();
        $detail = $this->detail($body);

        if ($response->successful()) {
            $outcome = is_array($body) ? strtolower((string) ($body['status'] ?? '')) : '';

            if ($outcome === 'success') {
                $id = $this->messageId($body['data'] ?? null);

                // A "success" that only lists bad numbers accepted nothing.
                return $id === null && $this->onlyInvalidNumbers($body['data'] ?? null)
                    ? $this->failure(SmsResult::failed('Arkesel rejected the number as invalid.'))
                    : SmsResult::sent($id);
            }

            return $this->failure($outcome === ''
                ? SmsResult::unknown("Arkesel answered HTTP {$status} with something we can't read.")
                : SmsResult::failed("Arkesel refused it: {$detail}"));
        }

        if (($status >= 400 && $status < 500) || $status === 503) {
            return $this->failure(SmsResult::failed("Arkesel refused it (HTTP {$status}): {$detail}"));
        }

        return $this->failure(SmsResult::unknown("Arkesel error (HTTP {$status}): it may or may not have been sent."));
    }

    /** The provider's message id: data.id, or data[*].id (both shapes appear in Arkesel's examples). */
    private function messageId(mixed $data): ?string
    {
        if (! is_array($data)) {
            return null;
        }
        $id = $data['id'] ?? null;
        foreach ($data as $item) {
            $id ??= is_array($item) ? ($item['id'] ?? null) : null;
        }

        return is_scalar($id) ? (string) $id : null;
    }

    private function onlyInvalidNumbers(mixed $data): bool
    {
        if (! is_array($data) || $data === []) {
            return false;
        }
        foreach ($data as $key => $item) {
            $keys = is_array($item) ? array_keys($item) : [$key];
            foreach ($keys as $k) {
                if (! str_contains(strtolower((string) $k), 'invalid')) {
                    return false;
                }
            }
        }

        return true;
    }

    private function detail(mixed $body): string
    {
        $message = is_array($body) ? ($body['message'] ?? $body['error'] ?? $body['status'] ?? '') : '';
        $message = is_string($message) ? $message : (string) json_encode($message);

        return $message !== '' ? mb_substr($this->scrub($message), 0, 150) : 'no reason given';
    }

    /** The key must never reach a log or the database, even if the provider echoes it back. */
    private function scrub(string $text): string
    {
        return filled($this->apiKey) ? str_replace($this->apiKey, '***', $text) : $text;
    }

    private function failure(SmsResult $result): SmsResult
    {
        // No number, no message text, no key.
        Log::warning('Arkesel SMS not confirmed', ['status' => $result->status, 'error' => $result->error]);

        return $result;
    }
}
