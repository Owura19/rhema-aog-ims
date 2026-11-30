<?php

namespace Tests\Feature\Sms;

use App\Contracts\SmsSender;
use App\Jobs\SendSmsJob;
use App\Models\Member;
use App\Models\SmsLog;
use App\Services\Sms\FakeSmsSender;
use App\Services\Sms\SmsResult;
use App\Services\Sms\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/** Retries on the real database queue: clear failures are retried, anything unclear never is. */
class SmsQueueTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['queue.default' => 'database']);
        $this->travelTo(now()->startOfSecond());
    }

    private function sms(): FakeSmsSender
    {
        return $this->app->make(SmsSender::class);
    }

    private function queueOne(): SmsLog
    {
        $member = Member::create(['first_name' => 'Ama', 'last_name' => 'Mensah', 'phone' => '0241234567']);

        return $this->app->make(SmsService::class)
            ->queue('attendance', $member, ['service' => 'Sunday Service', 'date' => '29 Nov 2026'], 'attendance:1');
    }

    private function work(): void
    {
        $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0])->assertSuccessful();
    }

    private function waiting(): int
    {
        return DB::table('jobs')->count();
    }

    public function test_a_queued_text_goes_out_when_the_worker_picks_it_up(): void
    {
        $log = $this->queueOne();

        $this->assertSame(1, $this->waiting());
        $this->assertSame([], $this->sms()->messages);

        $this->work();

        $this->assertSame(SmsLog::SENT, $log->refresh()->status);
        $this->assertSame(0, $this->waiting());
    }

    public function test_a_clear_failure_is_tried_three_times_with_a_pause_then_marked_failed(): void
    {
        $this->sms()->results = array_fill(0, 3, SmsResult::failed('Rejected'));
        $log = $this->queueOne();

        $this->work();
        $this->assertSame(SmsLog::QUEUED, $log->refresh()->status);
        $this->assertSame(1, $log->attempts);

        $this->work();                                   // too soon: nothing happens
        $this->assertCount(1, $this->sms()->messages);

        $this->travel(11)->seconds();
        $this->work();
        $this->assertSame(SmsLog::QUEUED, $log->refresh()->status);
        $this->assertSame(2, $log->attempts);

        $this->travel(30)->seconds();
        $this->work();                                   // the second pause is longer
        $this->assertCount(2, $this->sms()->messages);

        $this->travel(31)->seconds();
        $this->work();

        $log->refresh();
        $this->assertSame(SmsLog::FAILED, $log->status);
        $this->assertSame(3, $log->attempts);
        $this->assertSame('Rejected', $log->error);
        $this->assertCount(3, $this->sms()->messages);
        $this->assertSame(0, $this->waiting());
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    public function test_a_retry_that_works_ends_as_sent(): void
    {
        $this->sms()->results = [SmsResult::failed('Busy')];
        $log = $this->queueOne();

        $this->work();
        $this->travel(11)->seconds();
        $this->work();

        $log->refresh();
        $this->assertSame(SmsLog::SENT, $log->status);
        $this->assertSame(2, $log->attempts);
        $this->assertNull($log->error);
        $this->assertSame(0, $this->waiting());
    }

    public function test_an_unclear_result_is_never_retried(): void
    {
        $this->sms()->results = [SmsResult::unknown('No clear answer')];
        $log = $this->queueOne();

        $this->work();
        $this->travel(1)->hours();
        $this->work();

        $log->refresh();
        $this->assertSame(SmsLog::UNKNOWN, $log->status);
        $this->assertSame('No clear answer', $log->error);
        $this->assertCount(1, $this->sms()->messages);
        $this->assertSame(0, $this->waiting());
    }

    public function test_an_arkesel_timeout_is_unknown_requested_once_and_leaks_no_key(): void
    {
        $key = 'queue-key-ZZ9-never-logged';
        $logged = [];
        Event::listen(function (MessageLogged $event) use (&$logged) {
            $logged[] = $event->message . ' ' . json_encode($event->context);
        });
        config(['sms.driver' => 'arkesel', 'sms.arkesel.key' => $key]);
        $this->app->forgetInstance(SmsSender::class);
        Http::preventStrayRequests();
        $requests = 0;
        Http::fake(function ($request) use (&$requests) {
            $requests++;

            return Http::failedConnection('cURL error 28: Operation timed out')($request);
        });

        $log = $this->queueOne();
        $this->work();
        $this->travel(1)->hours();
        $this->work();

        $this->assertSame(1, $requests);
        $this->assertSame(SmsLog::UNKNOWN, $log->refresh()->status);
        $this->assertSame(0, $this->waiting());
        $this->assertStringNotContainsString($key, json_encode(DB::table('sms_logs')->get()));
        $this->assertStringNotContainsString($key, implode("\n", $logged));
    }

    public function test_an_arkesel_refusal_is_retried_and_the_key_stays_out_of_the_log_table(): void
    {
        $key = 'queue-key-ZZ9-never-logged';
        config(['sms.driver' => 'arkesel', 'sms.arkesel.key' => $key]);
        $this->app->forgetInstance(SmsSender::class);
        Http::preventStrayRequests();
        Http::fake(['sms.arkesel.com/*' => Http::response(['message' => "Bad key {$key}"], 401)]);

        $log = $this->queueOne();
        foreach ([0, 11, 61] as $wait) {
            $this->travel($wait)->seconds();
            $this->work();
        }

        $log->refresh();
        $this->assertSame(SmsLog::FAILED, $log->status);
        $this->assertStringContainsString('401', $log->error);
        $this->assertStringNotContainsString($key, json_encode(DB::table('sms_logs')->get()));
        Http::assertSentCount(3);
    }

    public function test_a_sender_that_blows_up_leaves_the_text_unknown(): void
    {
        $this->app->instance(SmsSender::class, new class extends FakeSmsSender
        {
            public function send(string $to, string $message): SmsResult
            {
                throw new RuntimeException('boom');
            }
        });
        $log = $this->queueOne();

        $this->work();

        $this->assertSame(SmsLog::UNKNOWN, $log->refresh()->status);
        $this->assertSame(0, $this->waiting());
    }

    public function test_when_the_queue_gives_up_a_waiting_row_is_marked_failed(): void
    {
        $log = $this->queueOne();

        (new SendSmsJob($log->id))->failed(new RuntimeException('gave up'));

        $this->assertSame(SmsLog::FAILED, $log->refresh()->status);
    }

    public function test_without_a_real_queue_a_clear_failure_is_failed_at_once(): void
    {
        config(['queue.default' => 'sync']);
        $this->sms()->results = [SmsResult::failed('Rejected')];

        $log = $this->queueOne()->refresh();

        $this->assertSame(SmsLog::FAILED, $log->status);
        $this->assertSame(1, $log->attempts);
    }
}
