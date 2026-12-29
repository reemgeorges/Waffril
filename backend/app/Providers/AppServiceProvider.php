<?php

namespace App\Providers;

use App\Contracts\Delivery\DistanceCalculator;
use App\Contracts\Messaging\TextMessageGateway;
use App\Contracts\Push\PushTransport;
use App\Exceptions\Handler;
use App\Listeners\RealtimeDomainSubscriber;
use App\Models\DriverRating;
use App\Models\OrderRating;
use App\Models\PersonalAccessToken;
use App\Policies\DriverRatingPolicy;
use App\Policies\NotificationPolicy;
use App\Policies\OrderRatingPolicy;
use App\Policies\RolePolicy;
use App\Services\Functional\AdminAuthService;
use App\Services\Functional\UserAuthService;
use App\Services\Messaging\TextMessenger;
use App\Services\Model\Category\CategoryService;
use App\Services\Model\City\CityService;
use App\Services\Model\Currency\CurrencyService;
use App\Services\Model\DeliveryArea\DeliveryAreaService;
use App\Services\Model\DeliveryFeeRule\DeliveryFeeRuleService;
use App\Services\Model\Setting\SettingManagementService;
use App\Services\Model\Test\TestService;
use App\Services\Model\User\UserService;
use App\Services\Monitoring\ErrorMonitor;
use App\Services\Plus\StorePlusDiscounts;
use App\Services\Push\FakePushTransport;
use App\Services\Push\FcmHttpV1Transport;
use App\Support\Broadcasting\RecordingBroadcaster;
use App\Support\Phone\PhoneNumber;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Translatable\Facades\Translatable;

class AppServiceProvider extends ServiceProvider
{
    protected $facades = [
        'CategoryService' => CategoryService::class,

        'TestService' => TestService::class,

        'UserService' => UserService::class,

        'AdminAuthService' => AdminAuthService::class,

        'UserAuthService' => UserAuthService::class,

        // WAFFRLI P0 Foundation (2026-10-30)
        'SettingManagementService' => SettingManagementService::class,

        'CurrencyService' => CurrencyService::class,

        'CityService' => CityService::class,

        'DeliveryAreaService' => DeliveryAreaService::class,

        'DeliveryFeeRuleService' => DeliveryFeeRuleService::class,

    ];

    /**
     * Register any application services.
     */
    public function register(): void
    {
        foreach ($this->facades as $facade => $service) {
            $this->app->singleton($facade, function ($app) use ($service) {
                return $app->make($service);
            });
        }

        // Request/job scoped: the store → PLUS percentage map is never stale across writes (2026-12-11).
        $this->app->scoped(StorePlusDiscounts::class);

        $this->app->singleton(ExceptionHandler::class, Handler::class);

        // WAFFRLI customer identity (2026-11-03): OTP text transport (fake | twilio).
        $this->app->bind(TextMessageGateway::class, fn () => TextMessenger::gatewayFor((string) config('waffrli.messaging.driver', 'fake')));

        // WAFFRLI (2026-11-03): push transport (fcm | fake), resolved per job.
        $this->app->bind(PushTransport::class, fn () => config('waffrli.push.driver') === 'fcm'
            ? new FcmHttpV1Transport
            : new FakePushTransport);

        // WAFFRLI P0 (2026-10-30): replaceable delivery-distance strategy,
        // chosen by config('delivery.distance_strategy'). Haversine is a
        // provisional technical assumption, not a business rule.
        $this->app->bind(DistanceCalculator::class, function ($app) {
            $strategy = config('delivery.distance_strategy', 'haversine');
            $class = config("delivery.distance_strategies.{$strategy}");

            if (! $class) {
                throw new \InvalidArgumentException("Unknown delivery distance strategy [{$strategy}].");
            }

            return $app->make($class);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->registerAuthRateLimiters();

        // WAFFRLI (2026-12-12): links built during a request (admin alerts,
        // Filament URLs) must use the public APP_URL, not the address the
        // request arrived on. Web orders reach Laravel through the BFF on the
        // private Docker network (http://backend-web:8080), so an alert raised
        // there pointed admins to a host their browser cannot resolve.
        self::pinRootUrl();

        // WAFFRLI (2026-11-21, capacity audit): at most one `last_used_at`
        // write per token per minute instead of one per API request.
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        // WAFFRLI (2026-11-16): unexpected errors are also stored, grouped and
        // scrubbed, for Monitoring → Errors. Logging is unchanged.
        $this->app->make(ExceptionHandler::class)->reportable(function (\Throwable $e): void {
            ErrorMonitor::capture($e);
        });

        // WAFFRLI (2026-11-04): database translations (spatie/laravel-translatable).
        // A missing translation falls back to APP_FALLBACK_LOCALE, then to any
        // language that exists, so an Arabic-only value never renders empty.
        Translatable::fallback(fallbackAny: true);

        // WAFFRLI (2026-11-03): domain events → realtime operations alerts.
        Event::subscribe(RealtimeDomainSubscriber::class);

        // WAFFRLI (2026-11-03): in-memory broadcaster used by automated tests.
        Broadcast::extend('recording', fn ($app, array $config) => new RecordingBroadcaster(
            Broadcast::pusher($config)
        ));

        // WAFFRLI (2026-11-03): private channels of the ONE Reverb server. The
        // auth endpoints (one per identity) are plain routes using
        // App\Http\Controllers\Realtime\BroadcastAuthController: see
        // routes/web.php (admin_web session) and routes/api/v1/{customer,driver}.php.
        require base_path('routes/channels.php');

        // WAFFRLI (2026-10-31): policies for vendor models used by the admin panel.
        Gate::policy(Role::class, RolePolicy::class);
        Gate::policy(DatabaseNotification::class, NotificationPolicy::class);
        Gate::policy(OrderRating::class, OrderRatingPolicy::class);
        Gate::policy(DriverRating::class, DriverRatingPolicy::class);
    }

    /** The phone a customer OTP request targets, normalized as CustomerPhoneRequest does. */
    public static function otpPhoneKey(Request $request): string
    {
        $phone = $request->input('phone');
        $country = $request->input('country_code');
        if (! is_scalar($phone)) {
            return '';
        }
        $code = is_scalar($country) && (string) $country !== '' ? PhoneNumber::countryCode((string) $country) : null;

        return PhoneNumber::syrianMobile((string) $phone) ?? PhoneNumber::normalize((string) $phone, $code) ?? trim((string) $phone);
    }

    /**
     * Phase 3C (2026-10-25) — endpoint rate limiting. Before this, every
     * login/register/reset/phone/email-change route had NO HTTP-layer
     * throttle at all — App\Services\Auth\OtpService's own rate limits
     * only apply once a request reaches the OTP engine, so password-guess
     * brute forcing against login() (which never touches OTP) was
     * completely unthrottled. Keyed by IP + the submitted identifier
     * (email/phone), not IP alone, so one attacker can't exhaust a single
     * victim's budget from many IPs, nor one noisy IP block every other
     * user behind it (e.g. shared NAT/corporate egress).
     */
    protected function registerAuthRateLimiters(): void
    {
        RateLimiter::for('auth-login', function (Request $request) {
            $identifier = (string) ($request->input('email') ?: $request->input('phone_number') ?: $request->input('social_id'));

            return Limit::perMinute(10)->by($request->ip().'|'.$identifier);
        });

        // WAFFRLI customer API (2026-11-03).
        RateLimiter::for('customer-otp', function (Request $request) {
            return [
                Limit::perMinute(5)->by('customer-otp-ip:'.$request->ip()),
                // Keyed on the NORMALIZED number, so "0938 764 750", "938764750"
                // and "+963938764750" share one bucket (2026-12-05).
                Limit::perMinute(3)->by('customer-otp-phone:'.hash('sha256', self::otpPhoneKey($request))),
            ];
        });

        RateLimiter::for('customer-otp-verify', function (Request $request) {
            return Limit::perMinute(20)->by('customer-otp-verify-ip:'.$request->ip());
        });

        // Public, read-only app content (terms, FAQ).
        RateLimiter::for('customer-support', fn (Request $request) => Limit::perMinute(30)->by('customer-support:'.$request->ip()));
        // 2026-12-20: public app version check (customer and driver apps, once per launch).
        RateLimiter::for('app-version', fn (Request $request) => Limit::perMinute(60)->by('app-version:'.$request->ip()));
        RateLimiter::for('customer-content', fn (Request $request) => Limit::perMinute(60)->by('customer-content:'.$request->ip()));

        RateLimiter::for('customer-api', function (Request $request) {
            return Limit::perMinute(180)->by('customer:'.($request->user('user')?->getKey() ?? $request->ip()));
        });

        RateLimiter::for('customer-checkout', function (Request $request) {
            return Limit::perMinute(10)->by('customer-checkout:'.($request->user('user')?->getKey() ?? $request->ip()));
        });

        // WAFFRLI driver API (2026-11-02).
        RateLimiter::for('driver-login', function (Request $request) {
            return Limit::perMinute(5)->by($request->ip().'|driver|'.(string) $request->input('phone'));
        });

        RateLimiter::for('driver-takeover', function (Request $request) {
            return Limit::perMinute(10)->by('driver-takeover:'.$request->ip());
        });

        RateLimiter::for('driver-api', function (Request $request) {
            return Limit::perMinute(120)->by('driver:'.($request->user('driver')?->getKey() ?? $request->ip()));
        });

        // WAFFRLI Store Application (2026-12-26, phase 6): per username and address, per address, and
        // per username from anywhere (a distributed guess of one store's password).
        RateLimiter::for('store-login', function (Request $request) {
            $username = mb_strtolower(trim((string) (is_scalar($request->input('username')) ? $request->input('username') : '')));

            return [
                Limit::perMinute(5)->by('store-login:'.$request->ip().'|'.$username),
                Limit::perMinute(20)->by('store-login-ip:'.$request->ip()),
                Limit::perHour(60)->by('store-login-user:'.$username),
            ];
        });

        RateLimiter::for('store-password', function (Request $request) {
            return Limit::perMinute(5)->by('store-password:'.($request->user('store')?->getKey() ?? $request->ip()));
        });

        RateLimiter::for('store-api', function (Request $request) {
            return Limit::perMinute(180)->by('store:'.($request->user('store')?->currentAccessToken()?->getKey() ?? $request->ip()));
        });

        // GPS pings: roughly one every 5 s is plenty for the map.
        RateLimiter::for('driver-location', function (Request $request) {
            return Limit::perMinute(12)->by('driver-location:'.($request->user('driver')?->getKey() ?? $request->ip()));
        });

        // Navigation routes (2026-12-17): cached server side; the app asks only on a new
        // leg, real deviation or a retry, so this ceiling is never reached in normal use.
        RateLimiter::for('driver-route', function (Request $request) {
            return Limit::perMinute(max(1, (int) config('waffrli.routing.driver_requests_per_minute', 20)))
                ->by('driver-route:'.($request->user('driver')?->getKey() ?? $request->ip()));
        });

        RateLimiter::for('auth-otp-endpoint', function (Request $request) {
            $identifier = (string) ($request->input('email') ?: $request->input('phone_number') ?: $request->input('id'));

            return Limit::perMinute(5)->by($request->ip().'|'.$identifier);
        });
    }

    /**
     * In production, generate every absolute URL from APP_URL (scheme and
     * host), whatever host the current request used. Other environments keep
     * Laravel's default (the request host) so local and test URLs still work.
     */
    public static function pinRootUrl(): void
    {
        $root = rtrim((string) config('app.url'), '/');
        if (! app()->environment('production') || ! preg_match('#^https?://[^/]+#', $root)) {
            return;
        }

        URL::forceRootUrl($root);
        URL::forceScheme((string) parse_url($root, PHP_URL_SCHEME));
    }
}
