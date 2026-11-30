<?php

namespace Tests\Feature\Sms;

use App\Contracts\SmsSender;
use App\Models\Member;
use App\Models\PhoneVerificationCode;
use App\Models\User;
use App\Services\Sms\SmsResult;
use App\Services\Sms\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Auth\Concerns\ActivationHelpers;
use Tests\TestCase;

/**
 * A login code that can't be sent is reported, never claimed as sent — and once that happens every
 * number, member or not, gets the identical answer for a few minutes.
 */
class LoginCodeFailureTest extends TestCase
{
    use ActivationHelpers, RefreshDatabase;

    private const MEMBER  = '0241111111';
    private const OTHER   = '0242222222';   // also a member
    private const UNKNOWN = '0245555555';

    private const BODY = [
        'message' => 'We could not send the code. Please try again in a few minutes or contact the church office.',
        'code'    => 'sms_unavailable',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->member(self::MEMBER);
        $this->member(self::OTHER);
    }

    private function assertCouldNotSend(TestResponse $response): void
    {
        $response->assertStatus(503)->assertExactJson(self::BODY);
        $this->assertNull($response->headers->get('Retry-After'));
    }

    private function forgot(string $phone): TestResponse
    {
        return $this->postJson('/api/v1/auth/password/forgot', ['phone' => $phone]);
    }

    private function account(string $e164): void
    {
        User::factory()->create(['email' => null, 'login_phone' => $e164, 'is_active' => true]);
    }

    public static function results(): array
    {
        return [
            'rejected' => [SmsResult::failed('Rejected')],
            'unclear'  => [SmsResult::unknown('Timed out')],
        ];
    }

    #[DataProvider('results')]
    public function test_a_failed_activation_code_is_reported(SmsResult $result): void
    {
        $this->sms()->results = [$result];

        $this->assertCouldNotSend($this->requestCode(self::MEMBER));
    }

    #[DataProvider('results')]
    public function test_a_failed_password_reset_code_is_reported(SmsResult $result): void
    {
        $this->account('+233241111111');
        $this->sms()->results = [$result];

        $this->assertCouldNotSend($this->forgot(self::MEMBER));
    }

    public function test_after_a_failure_every_number_gets_the_identical_answer_and_nothing_is_tried(): void
    {
        $this->account('+233242222222');
        $this->sms()->results = [SmsResult::failed('Rejected')];
        $this->assertCouldNotSend($this->requestCode(self::MEMBER));

        foreach ([self::MEMBER, self::OTHER, self::UNKNOWN] as $phone) {
            $this->assertCouldNotSend($this->requestCode($phone));
            $this->assertCouldNotSend($this->forgot($phone));
        }

        $this->assertCount(1, $this->sms()->messages);
        $this->assertSame(1, PhoneVerificationCode::count());
    }

    /** The remaining leak, written down: only the request that meets the failure differs. */
    public function test_before_any_failure_an_unknown_number_still_gets_the_neutral_answer(): void
    {
        $this->sms()->results = [SmsResult::failed('Rejected')];

        $this->requestCode(self::UNKNOWN)->assertStatus(202);   // nothing is sent to it, so nothing can fail
        $this->assertCouldNotSend($this->requestCode(self::MEMBER));
        $this->assertCouldNotSend($this->requestCode(self::UNKNOWN));
    }

    public function test_codes_work_again_after_the_pause(): void
    {
        $this->travelTo(now()->startOfSecond());
        $this->sms()->results = [SmsResult::failed('Rejected')];
        $this->requestCode(self::MEMBER)->assertStatus(503);

        $this->travel(299)->seconds();
        $this->requestCode(self::MEMBER)->assertStatus(503);

        $this->travel(2)->seconds();
        $this->requestCode(self::UNKNOWN)->assertStatus(202);
        $this->requestCode(self::MEMBER)->assertStatus(202);
        $this->assertNotNull($this->lastCodeSentTo('+233241111111'));
    }

    public function test_requests_turned_away_by_the_pause_use_none_of_the_allowance(): void
    {
        $this->sms()->results = [SmsResult::failed('Rejected')];
        $this->requestCode(self::MEMBER)->assertStatus(503);    // counted: 1 of 3
        for ($i = 0; $i < 4; $i++) {      // (the route itself allows 5 a minute per number)
            $this->requestCode(self::MEMBER)->assertStatus(503);
        }

        $this->travel(6)->minutes();

        $this->requestCode(self::MEMBER)->assertStatus(202);
        $this->requestCode(self::MEMBER)->assertStatus(202);
        $this->requestCode(self::MEMBER)->assertStatus(429);
    }

    public function test_a_code_that_is_accepted_pauses_nothing(): void
    {
        $this->requestCode(self::MEMBER)->assertStatus(202);
        $this->requestCode(self::OTHER)->assertStatus(202);

        $this->assertCount(2, $this->sms()->messages);
    }

    public function test_a_failed_church_text_does_not_pause_codes(): void
    {
        $this->sms()->results = [SmsResult::failed('Rejected')];
        $this->app->make(SmsService::class)->queue('birthday', Member::firstOrFail(), [], 'birthday:1');

        $this->requestCode(self::MEMBER)->assertStatus(202);
    }

    public static function arkeselProblems(): array
    {
        return ['refused' => [401], 'server error' => [500], 'timeout' => [null]];
    }

    #[DataProvider('arkeselProblems')]
    public function test_arkesel_problems_reach_the_member_as_could_not_send(?int $status): void
    {
        config(['sms.driver' => 'arkesel', 'sms.arkesel.key' => 'code-key-ZZ9']);
        $this->app->forgetInstance(SmsSender::class);
        Http::preventStrayRequests();
        Http::fake(['sms.arkesel.com/*' => $status === null
            ? Http::failedConnection('cURL error 28: Operation timed out')
            : Http::response(['message' => 'no'], $status)]);

        $this->assertCouldNotSend($this->requestCode(self::MEMBER));
    }
}
