<?php

namespace App\Providers;

use App\Contracts\SmsSender;
use App\Services\Sms\ArkeselSmsSender;
use App\Services\Sms\FakeSmsSender;
use App\Services\Sms\LogSmsSender;
use App\Support\PhoneNumber;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // SMS sending (config/sms.php). A singleton, so tests can read what the fake "sent".
        $this->app->singleton(SmsSender::class, fn () => match ($driver = config('sms.driver')) {
            'log'     => new LogSmsSender(),
            'fake'    => new FakeSmsSender(),
            'arkesel' => new ArkeselSmsSender(
                config('sms.arkesel.key'),
                (string) config('sms.sender_id'),
                config('sms.arkesel.url'),
                config('sms.arkesel.timeout'),
            ),
            default   => throw new InvalidArgumentException("Unknown SMS driver [{$driver}]."),
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureApiRateLimits();

        // @cedis($amount) → "GH₵ 1,250.00" on web pages.
        Blade::directive('cedis', fn (string $expression) => "<?php echo e(\\App\\Support\\Cedis::format({$expression})); ?>");
    }

    /**
     * Mobile API rate limits. Many members reach us from the same carrier IP
     * (MTN etc. use carrier-grade NAT), so per-IP limits are deliberately generous
     * and the real guards are per-user / per-phone.
     */
    private function configureApiRateLimits(): void
    {
        // Every /api route (attached to the 'api' group in bootstrap/app.php).
        RateLimiter::for('api', function (Request $request) {
            // The group runs before auth middleware, so resolve the token user explicitly.
            $user = $request->user('sanctum');

            return $user
                ? Limit::perMinute(60)->by('api-user:' . $user->getAuthIdentifier())
                : Limit::perMinute(120)->by('api-ip:' . $request->ip());
        });

        // Code requests and login (used from Step 3). Hourly SMS limits per phone come with Step 3.
        RateLimiter::for('api-auth', function (Request $request) {
            $phone = PhoneNumber::normalise((string) $request->input('phone'));

            return [
                // Same number in any spelling shares one bucket; unparseable input is bucketed per IP.
                Limit::perMinute(5)->by('api-auth-phone:' . ($phone ?? 'invalid:' . $request->ip())),
                Limit::perMinute(100)->by('api-auth-ip:' . $request->ip()),
            ];
        });

        // Biometric bridge: 60/min per connection key (a device), and 120/min per IP overall so
        // guessing keys is slowed too. Runs BEFORE the key check, so it keys on a hash of the
        // bearer token, never the token itself.
        RateLimiter::for('bridge', function (Request $request) {
            $token = (string) $request->bearerToken();

            return [
                Limit::perMinute(60)->by('bridge-key:' . ($token !== '' ? hash('sha256', $token) : 'none:' . $request->ip())),
                Limit::perMinute(120)->by('bridge-ip:' . $request->ip()),
            ];
        });

        // PUT /me/password: limits guessing of the current password.
        RateLimiter::for('password-change', function (Request $request) {
            $user = $request->user('sanctum');

            return Limit::perMinute(5)->by('password-change:' . ($user?->getAuthIdentifier() ?? $request->ip()));
        });

        $this->configureCommunityRateLimits();
    }

    /**
     * Community feed limits per member (config/community.php rate_limits: [attempts, minutes]).
     * Photos are keyed by the signed viewer id (the URL carries no token).
     */
    private function configureCommunityRateLimits(): void
    {
        foreach (['posts', 'comments', 'likes', 'reports'] as $action) {
            RateLimiter::for("community-{$action}", function (Request $request) use ($action) {
                [$attempts, $minutes] = config("community.rate_limits.{$action}");
                $member = $request->user()?->member_id;

                return Limit::perMinutes((int) $minutes, (int) $attempts)
                    ->by("community-{$action}:" . ($member ?? 'ip:' . $request->ip()));
            });
        }

        RateLimiter::for('community-photos', fn (Request $request) => Limit::perMinute(600)
            ->by('community-photos:' . (int) $request->query('viewer')));
    }
}
