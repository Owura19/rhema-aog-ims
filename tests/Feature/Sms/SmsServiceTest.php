<?php

namespace Tests\Feature\Sms;

use App\Contracts\SmsSender;
use App\Jobs\SendSmsJob;
use App\Models\Member;
use App\Models\SmsLog;
use App\Services\Auth\SmsCodeSender;
use App\Services\Sms\FakeSmsSender;
use App\Services\Sms\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Who gets a church text, what is recorded, and the promise of one text per event. */
class SmsServiceTest extends TestCase
{
    use RefreshDatabase;

    private const DATA = ['amount' => 50, 'date' => '29 Nov 2026', 'reference' => 'TXN-000123', 'service' => 'Sunday Service'];

    private function sms(): FakeSmsSender
    {
        return $this->app->make(SmsSender::class);
    }

    private function service(): SmsService
    {
        return $this->app->make(SmsService::class);
    }

    private function member(?string $phone = '0241234567', ?string $alt = null, array $more = []): Member
    {
        return Member::create(['first_name' => 'Ama', 'last_name' => 'Mensah', 'phone' => $phone, 'alt_phone' => $alt] + $more);
    }

    public function test_it_records_the_text_and_queues_a_job(): void
    {
        Queue::fake();
        $member = $this->member('024 123 4567');

        $log = $this->service()->queue('tithe', $member, self::DATA, 'tithe:1', related: $member);

        $this->assertSame(SmsLog::QUEUED, $log->status);
        $this->assertSame('233241234567', $log->phone);
        $this->assertSame($member->id, $log->member_id);
        $this->assertSame(
            'Dear Ama, we received your tithe of GHS 50.00 on 29 Nov 2026. Ref TXN-000123. God bless you. - Rhema AoG',
            $log->message,
        );
        $this->assertSame(1, $log->segments);
        $this->assertSame(0, $log->attempts);
        $this->assertTrue($log->related->is($member));
        Queue::assertPushed(SendSmsJob::class, fn (SendSmsJob $job) => $job->smsLogId === $log->id);
        $this->assertSame([], $this->sms()->messages);
    }

    public function test_running_the_job_sends_the_text(): void
    {
        $log = $this->service()->queue('attendance', $this->member(), self::DATA, 'attendance:1')->refresh();

        $this->assertSame(SmsLog::SENT, $log->status);
        $this->assertSame(1, $log->attempts);
        $this->assertSame('fake-1', $log->provider_message_id);
        $this->assertNull($log->error);
        $this->assertSame([$log->message], $this->sms()->messagesTo('+233241234567'));
    }

    public static function numbers(): array
    {
        return [
            'phone first'                  => ['0241234567', '0551234567', '233241234567', null],
            'international spelling'       => ['+233 24 123 4567', null, '233241234567', null],
            'alt when phone is empty'      => [null, '055-123-4567', '233551234567', null],
            'alt when phone is invalid'    => ['12345', '0551234567', '233551234567', null],
            'alt when phone is fixed line' => ['0302123456', '0551234567', '233551234567', null],
            'only a fixed line'            => ['0302123456', null, null, SmsService::SKIP_FIXED_LINE],
            'two fixed lines'              => ['0322123456', '+233302123456', null, SmsService::SKIP_FIXED_LINE],
            'nothing valid'                => ['n/a', null, null, SmsService::SKIP_NO_PHONE],
            'no number at all'             => [null, null, null, SmsService::SKIP_NO_PHONE],
        ];
    }

    #[DataProvider('numbers')]
    public function test_it_picks_a_mobile_number_and_skips_fixed_lines(?string $phone, ?string $alt, ?string $expected, ?string $skip): void
    {
        $log = $this->service()->queue('attendance', $this->member($phone, $alt), self::DATA, 'attendance:1')->refresh();

        $this->assertSame($expected, $log->phone);
        $this->assertSame($skip, $log->skip_reason);
        $this->assertSame($skip === null ? SmsLog::SENT : SmsLog::SKIPPED, $log->status);
        $this->assertCount($skip === null ? 1 : 0, $this->sms()->messages);
    }

    public function test_an_opted_out_member_is_not_queued(): void
    {
        Queue::fake();
        $member = $this->member(more: ['sms_opt_out' => true]);

        foreach (['tithe', 'attendance', 'birthday'] as $type) {
            $log = $this->service()->queue($type, $member, self::DATA, "{$type}:1");

            $this->assertSame(SmsLog::SKIPPED, $log->status);
            $this->assertSame(SmsService::SKIP_OPTED_OUT, $log->skip_reason);
        }
        Queue::assertNothingPushed();
    }

    public function test_the_choice_is_read_from_the_database_not_from_an_old_copy_of_the_member(): void
    {
        $stale = $this->member();
        Member::findOrFail($stale->id)->update(['sms_opt_out' => true]);

        $log = $this->service()->queue('attendance', $stale, self::DATA, 'attendance:1');

        $this->assertSame(SmsService::SKIP_OPTED_OUT, $log->skip_reason);
        $this->assertSame([], $this->sms()->messages);
    }

    public function test_opting_out_after_queuing_stops_the_send(): void
    {
        Queue::fake();
        $member = $this->member();
        $log = $this->service()->queue('attendance', $member, self::DATA, 'attendance:1');

        $member->update(['sms_opt_out' => true]);
        (new SendSmsJob($log->id))->handle($this->sms());

        $log->refresh();
        $this->assertSame(SmsLog::SKIPPED, $log->status);
        $this->assertSame(SmsService::SKIP_OPTED_OUT, $log->skip_reason);
        $this->assertNull($log->error);
        $this->assertSame([], $this->sms()->messages);
    }

    public function test_a_member_deleted_after_queuing_is_not_texted(): void
    {
        Queue::fake();
        $member = $this->member();
        $log = $this->service()->queue('attendance', $member, self::DATA, 'attendance:1');

        $member->delete();
        (new SendSmsJob($log->id))->handle($this->sms());

        $this->assertSame(SmsService::SKIP_NO_MEMBER, $log->refresh()->skip_reason);
        $this->assertSame([], $this->sms()->messages);
    }

    public function test_only_a_test_message_may_go_without_a_member(): void
    {
        $log = $this->service()->queue('attendance', null, self::DATA + ['name' => 'Friend'], 'attendance:1');

        $this->assertSame(SmsLog::SKIPPED, $log->status);
        $this->assertSame(SmsService::SKIP_NO_MEMBER, $log->skip_reason);

        $this->expectException(InvalidArgumentException::class);
        $this->service()->queue('attendance', null, self::DATA + ['name' => 'Friend'], 'attendance:2', phone: '0241234567');
    }

    public function test_login_codes_still_reach_an_opted_out_member(): void
    {
        $this->member(more: ['sms_opt_out' => true, 'membership_status' => 'Active']);

        // The code sender itself…
        $this->app->make(SmsCodeSender::class)->sendCode('+233241234567', '123456');
        $this->assertCount(1, $this->sms()->messages);

        // …and the app's activation endpoint.
        $this->postJson('/api/v1/auth/activation/request', ['phone' => '0241234567'])->assertStatus(202);
        $this->assertCount(2, $this->sms()->messagesTo('+233241234567'));
        $this->assertSame(0, SmsLog::count(), 'codes are never written to the SMS log');
    }

    public function test_shared_numbers_get_money_texts_while_the_switch_is_off(): void
    {
        $this->assertFalse(config('sms.skip_shared_numbers'));
        $member = $this->member('0241234567');
        $this->member('+233241234567');

        $log = $this->service()->queue('tithe', $member, self::DATA, 'tithe:1')->refresh();

        $this->assertSame(SmsLog::SENT, $log->status);
    }

    public static function sharedSpellings(): array
    {
        return [
            'same phone'                => ['phone', '0241234567'],
            'spaced alt phone'          => ['alt_phone', '+233 24 123 4567'],
            'dashes and brackets'       => ['phone', '(024) 123-4567'],
            'dotted international form' => ['alt_phone', '00233.24.123.4567'],
        ];
    }

    #[DataProvider('sharedSpellings')]
    public function test_the_switch_stops_money_texts_to_a_shared_number(string $column, string $spelling): void
    {
        config(['sms.skip_shared_numbers' => true]);
        $member = $this->member('0241234567');
        Member::create(['first_name' => 'Kofi', 'last_name' => 'Mensah', $column => $spelling]);

        $money = $this->service()->queue('tithe', $member, self::DATA, 'tithe:1');
        $other = $this->service()->queue('attendance', $member, self::DATA, 'attendance:1')->refresh();

        $this->assertSame(SmsLog::SKIPPED, $money->status);
        $this->assertSame(SmsService::SKIP_SHARED, $money->skip_reason);
        $this->assertSame(SmsLog::SENT, $other->status, 'only money texts are held back');
        $this->assertCount(1, $this->sms()->messages);
    }

    public function test_the_switch_leaves_unshared_numbers_alone(): void
    {
        config(['sms.skip_shared_numbers' => true]);
        $member = $this->member('0241234567', '0241234567');   // their own number twice
        $this->member('0551234567');
        $this->member('0241234567')->delete();                  // a deleted member doesn't count

        $log = $this->service()->queue('tithe', $member, self::DATA, 'tithe:1')->refresh();

        $this->assertSame(SmsLog::SENT, $log->status);
    }

    public function test_the_same_dedupe_key_never_texts_twice(): void
    {
        $member = $this->member();

        $first = $this->service()->queue('tithe', $member, self::DATA, 'tithe:1');
        $again = $this->service()->queue('tithe', $member, ['amount' => 999] + self::DATA, 'tithe:1');

        $this->assertSame($first->id, $again->id);
        $this->assertSame(1, SmsLog::count());
        $this->assertCount(1, $this->sms()->messages);
    }

    public function test_a_job_delivered_twice_sends_once(): void
    {
        Queue::fake();
        $log = $this->service()->queue('attendance', $this->member(), self::DATA, 'attendance:1');

        (new SendSmsJob($log->id))->handle($this->sms());
        (new SendSmsJob($log->id))->handle($this->sms());

        $this->assertCount(1, $this->sms()->messages);
        $this->assertSame(1, $log->refresh()->attempts);
    }

    public function test_a_missing_value_fails_loudly_and_records_nothing(): void
    {
        try {
            $this->service()->queue('tithe', $this->member(), ['amount' => 50], 'tithe:1');
            $this->fail('A template value was missing.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('{date}', $e->getMessage());
        }
        $this->assertSame(0, SmsLog::count());
    }

    public function test_production_never_pretends_to_send_through_a_driver_that_reaches_no_phone(): void
    {
        Queue::fake();
        $log = $this->service()->queue('attendance', $this->member(), self::DATA, 'attendance:1');

        config(['sms.driver' => 'log']);
        $this->app->forgetInstance(SmsSender::class);
        $this->app['env'] = 'production';
        (new SendSmsJob($log->id))->handle($this->app->make(SmsSender::class));
        $this->app['env'] = 'testing';

        $log->refresh();
        $this->assertSame(SmsLog::SKIPPED, $log->status);
        $this->assertSame(SmsService::SKIP_NOT_CONFIGURED, $log->skip_reason);
    }

    public function test_rows_older_than_twelve_months_are_pruned(): void
    {
        $old = $this->service()->queue('attendance', $this->member(), self::DATA, 'attendance:old');
        $old->forceFill(['created_at' => now()->subMonths(12)->subDay()])->save();
        $kept = $this->service()->queue('attendance', $this->member('0551234567'), self::DATA, 'attendance:new');
        $kept->forceFill(['created_at' => now()->subMonths(12)->addDay()])->save();

        $this->artisan('model:prune', ['--model' => [SmsLog::class]])->assertSuccessful();

        $this->assertSame([$kept->id], SmsLog::pluck('id')->all());
    }

    public function test_the_daily_prune_includes_the_sms_log(): void
    {
        $this->artisan('schedule:list')->assertSuccessful();   // loads routes/console.php

        $commands = collect($this->app->make(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->map(fn ($event) => (string) $event->command);

        $this->assertTrue($commands->contains(fn (string $c) => str_contains($c, 'model:prune') && str_contains($c, 'SmsLog')));
    }
}
