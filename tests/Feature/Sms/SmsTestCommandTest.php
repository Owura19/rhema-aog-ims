<?php

namespace Tests\Feature\Sms;

use App\Contracts\SmsSender;
use App\Models\SmsLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SmsTestCommandTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{0: int, 1: string} exit code and everything printed */
    private function runCommand(array $arguments): array
    {
        $code = Artisan::call('sms:test', $arguments);

        return [$code, trim(Artisan::output())];
    }

    private function useDriver(string $driver, string $key = ''): void
    {
        config(['sms.driver' => $driver, 'sms.arkesel.key' => $key]);
        $this->app->forgetInstance(SmsSender::class);
    }

    public function test_it_sends_one_message_and_prints_only_the_status(): void
    {
        [$code, $output] = $this->runCommand(['phone' => '024 123 4567', '--message' => 'Hello from the office']);

        $this->assertSame(0, $code);
        $this->assertSame('Status: sent', $output);
        $this->assertSame([['to' => '+233241234567', 'message' => 'Hello from the office']], $this->app->make(SmsSender::class)->messages);
        $log = SmsLog::sole();
        $this->assertSame('test', $log->type);
        $this->assertNull($log->member_id);
    }

    public function test_it_sends_at_once_even_when_texts_are_normally_queued(): void
    {
        config(['queue.default' => 'database']);

        [, $output] = $this->runCommand(['phone' => '0241234567']);

        $this->assertSame('Status: sent', $output);
        $this->assertSame('Test message from Rhema AoG.', SmsLog::sole()->message);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_it_refuses_a_driver_that_reaches_no_phone(): void
    {
        foreach ([['log', ''], ['arkesel', '']] as [$driver, $key]) {
            $this->useDriver($driver, $key);

            [$code, $output] = $this->runCommand(['phone' => '0241234567']);

            $this->assertSame(1, $code);
            $this->assertStringStartsWith('Not sent:', $output);
        }
        $this->assertSame(0, SmsLog::count());
    }

    public function test_it_refuses_an_invalid_number_or_a_fixed_line(): void
    {
        foreach (['12345', '0302123456'] as $phone) {
            [$code, $output] = $this->runCommand(['phone' => $phone]);

            $this->assertSame(1, $code);
            $this->assertStringNotContainsString($phone, $output);
        }
        $this->assertSame(0, SmsLog::count());
    }

    public function test_it_reports_what_arkesel_said_without_the_key_or_number(): void
    {
        $this->useDriver('arkesel', 'cmd-key-ZZ9');
        Http::preventStrayRequests();
        Http::fake(['sms.arkesel.com/*' => Http::sequence()
            ->push(['status' => 'success', 'data' => [['id' => 'x1']]])
            ->push(['message' => 'nope'], 401)
            ->push('oops', 500)]);

        foreach (['sent' => 0, 'failed' => 1, 'unknown' => 1] as $status => $exit) {
            [$code, $output] = $this->runCommand(['phone' => '0241234567']);

            $this->assertSame("Status: {$status}", $output);
            $this->assertSame($exit, $code);
        }
        Http::assertSentCount(3);
    }
}
