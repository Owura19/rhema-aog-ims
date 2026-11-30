<?php

namespace Tests\Feature\Sms;

use App\Contracts\SmsSender;
use App\Services\Sms\ArkeselSmsSender;
use App\Services\Sms\SmsResult;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The Arkesel driver against a faked HTTP client. Nothing here reaches the network. */
class ArkeselSmsSenderTest extends TestCase
{
    private const KEY = 'test-key-ZZ9-never-logged';
    private const URL = 'https://sms.arkesel.com/api/v2/sms/send';

    /** @var list<string> everything written to the log, with its context */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Event::listen(function (MessageLogged $event) {
            $this->logged[] = $event->message . ' ' . json_encode($event->context);
        });
        config([
            'sms.driver'      => 'arkesel',
            'sms.sender_id'   => 'RHEMAAOG',
            'sms.arkesel.key' => self::KEY,
            'sms.arkesel.url' => self::URL,
        ]);
        $this->app->forgetInstance(SmsSender::class);
    }

    private function send(): SmsResult
    {
        return $this->app->make(SmsSender::class)->send('+233241234567', 'Hello there');
    }

    public function test_config_selects_the_driver_and_it_reaches_real_phones(): void
    {
        $sender = $this->app->make(SmsSender::class);

        $this->assertInstanceOf(ArkeselSmsSender::class, $sender);
        $this->assertTrue($sender->deliversToRealPhones());
    }

    public function test_it_sends_the_documented_request(): void
    {
        Http::fake([self::URL => Http::response(['status' => 'success', 'data' => [['recipient' => '233241234567', 'id' => 'abc-1']]])]);

        $result = $this->send();

        $this->assertSame(SmsResult::SENT, $result->status);
        $this->assertSame('abc-1', $result->messageId);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->url() === self::URL
            && $request->hasHeader('api-key', self::KEY)
            && $request->isJson()
            && $request->data() === ['sender' => 'RHEMAAOG', 'message' => 'Hello there', 'recipients' => ['233241234567']]);
        $this->assertSame([], $this->logged);
    }

    public function test_it_reads_the_message_id_from_the_other_documented_shape(): void
    {
        Http::fake([self::URL => Http::response(['status' => 'success', 'data' => ['id' => 'msg_9', 'credits_used' => 1]])]);

        $this->assertSame('msg_9', $this->send()->messageId);
    }

    public function test_a_success_that_only_lists_an_invalid_number_is_a_failure(): void
    {
        Http::fake([self::URL => Http::response(['status' => 'success', 'data' => [['invalid numbers' => ['233241234567']]]])]);

        $this->assertSame(SmsResult::FAILED, $this->send()->status);
    }

    public static function answers(): array
    {
        return [
            'bad request'        => [400, ['status' => 'error', 'message' => 'Bad request'], SmsResult::FAILED],
            'bad key'            => [401, ['message' => 'Authentication failed'], SmsResult::FAILED],
            'no balance'         => [402, ['message' => 'Insufficient balance'], SmsResult::FAILED],
            'sender not allowed' => [403, ['message' => 'Sender ID not registered'], SmsResult::FAILED],
            'invalid data'       => [422, ['message' => 'Invalid recipients'], SmsResult::FAILED],
            'rate limited'       => [429, ['message' => 'Slow down'], SmsResult::FAILED],
            'unavailable'        => [503, 'Service Unavailable', SmsResult::FAILED],
            '200 but error'      => [200, ['status' => 'error', 'message' => 'Nope'], SmsResult::FAILED],
            '200 unreadable'     => [200, '<html>maintenance</html>', SmsResult::UNKNOWN],
            '200 empty'          => [200, '', SmsResult::UNKNOWN],
            'redirect'           => [302, '', SmsResult::UNKNOWN],
            'server error'       => [500, 'oops', SmsResult::UNKNOWN],
            'bad gateway'        => [502, 'oops', SmsResult::UNKNOWN],
            'gateway timeout'    => [504, 'oops', SmsResult::UNKNOWN],
        ];
    }

    #[DataProvider('answers')]
    public function test_each_answer_maps_to_a_result(int $status, array|string $body, string $expected): void
    {
        Http::fake([self::URL => Http::response($body, $status)]);

        $result = $this->send();

        $this->assertSame($expected, $result->status);
        $this->assertNotEmpty($result->error);
        Http::assertSentCount(1);   // the driver never retries by itself
    }

    public static function connectionErrors(): array
    {
        return [
            'DNS'                => ['cURL error 6: Could not resolve host', SmsResult::FAILED],
            'refused'            => ['cURL error 7: Failed to connect', SmsResult::FAILED],
            'TLS'                => ['cURL error 60: SSL certificate problem', SmsResult::FAILED],
            'timeout'            => ['cURL error 28: Operation timed out', SmsResult::UNKNOWN],
            'empty reply'        => ['cURL error 52: Empty reply from server', SmsResult::UNKNOWN],
            'connection reset'   => ['cURL error 56: Recv failure', SmsResult::UNKNOWN],
            'something unnamed'  => ['The connection broke', SmsResult::UNKNOWN],
        ];
    }

    #[DataProvider('connectionErrors')]
    public function test_connection_problems_are_failed_only_when_nothing_was_delivered(string $error, string $expected): void
    {
        Http::fake([self::URL => Http::failedConnection($error)]);

        $this->assertSame($expected, $this->send()->status);
    }

    public function test_the_key_never_appears_in_errors_or_logs_even_when_the_provider_echoes_it(): void
    {
        Http::fake([self::URL => Http::response(['status' => 'error', 'message' => 'Unknown key ' . self::KEY], 401)]);

        $result = $this->send();

        $this->assertStringNotContainsString(self::KEY, (string) $result->error);
        $this->assertStringContainsString('***', (string) $result->error);
        $this->assertNotEmpty($this->logged);
        $log = implode("\n", $this->logged);
        $this->assertStringNotContainsString(self::KEY, $log);
        $this->assertStringNotContainsString('233241234567', $log);
        $this->assertStringNotContainsString('Hello there', $log);
    }

    public function test_without_a_key_nothing_is_requested_and_no_phone_is_reached(): void
    {
        config(['sms.arkesel.key' => '']);
        $this->app->forgetInstance(SmsSender::class);
        Http::fake();

        $this->assertFalse($this->app->make(SmsSender::class)->deliversToRealPhones());
        $this->assertSame(SmsResult::FAILED, $this->send()->status);
        Http::assertNothingSent();
    }

    public function test_a_sender_name_longer_than_eleven_characters_is_refused(): void
    {
        config(['sms.sender_id' => 'RhemaAssembly']);
        $this->app->forgetInstance(SmsSender::class);
        Http::fake();

        $this->assertSame(SmsResult::FAILED, $this->send()->status);
        Http::assertNothingSent();
    }
}
