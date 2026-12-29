<?php

namespace Tests\Feature\Customer;

use App\Models\Otp;
use App\Services\Customer\Auth\PhoneOtpService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * WAFFRLI (2026-12-06) — regression tests for the OTP cooldown shown to the
 * app (a production report of "2313 seconds" instead of 60). Every provider
 * call is faked; no real OTP is ever sent.
 */
class OtpCooldownRegressionTest extends CustomerTestCase
{
    protected bool $seedDemo = false;

    protected const PHONE = '+963938764750';

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond(); // exact waits: a second passing between two requests must not change them
        config([
            'waffrli.messaging.driver' => 'lightotp',
            'waffrli.messaging.lightotp' => [
                'base_url' => 'https://api.lightotp.com', 'api_key' => 'test-only-key-0123456789', 'language' => 'ar', 'error_language' => 'en',
                'connect_timeout' => 2, 'timeout' => 3, 'retries' => 1, 'retry_delay_ms' => 0,
            ],
        ]);
        Http::preventStrayRequests();
    }

    protected function accept(): void
    {
        $n = 0;
        Http::fake(['api.lightotp.com/SendMessage' => function () use (&$n) {
            return Http::response(['id' => 'm'.(++$n), 'messageStatus' => 'Pending']);
        }]);
    }

    protected function request()
    {
        return $this->postJson('/api/v1/customer/auth/otp/request', ['phone' => self::PHONE]);
    }

    protected function sendCount(): int
    {
        return Http::recorded(fn ($r) => str_ends_with($r->url(), '/SendMessage'))->count();
    }

    protected function assertCooldown($response, int $seconds, string $source): void
    {
        $response->assertStatus(429)
            ->assertJsonPath('retry_after', $seconds)
            ->assertJsonPath('retry_after_source', $source)
            ->assertJsonPath('status', false)
            ->assertJsonPath('statusCode', 429)
            ->assertHeader('Retry-After', (string) $seconds);
    }

    public function test_the_normal_resend_cooldown_is_sixty_seconds(): void
    {
        $this->accept();
        $this->request()->assertOk()->assertJsonPath('data.resend_in', 60)->assertJsonPath('data.channel', 'whatsapp');
        $this->assertCooldown($this->request(), 60, PhoneOtpService::SOURCE_RESEND);
        $this->assertSame(1, $this->sendCount());
    }

    public function test_the_remaining_cooldown_shrinks_with_elapsed_time(): void
    {
        $this->accept();
        $this->request()->assertOk();
        $this->travel(25)->seconds();
        $response = $this->request();
        $this->assertCooldown($response, 35, PhoneOtpService::SOURCE_RESEND);
        $response->assertJsonPath('error', __('messages.customer.otp_cooldown', ['seconds' => 35]));
    }

    public function test_an_expired_cooldown_allows_a_new_send(): void
    {
        $this->accept();
        $this->request()->assertOk();
        $this->travel(61)->seconds();
        $this->request()->assertOk();
        $this->assertSame(2, $this->sendCount());
    }

    public function test_the_wait_never_exceeds_the_configured_cooldown_whatever_the_clock(): void
    {
        $this->accept();
        // A resend wait is at most otp.resend_cooldown_seconds, even if stored times look odd.
        $this->request()->assertOk();
        Otp::query()->update(['created_at' => now()->addHours(3)]);   // clock skew: the row is "in the future"
        $response = $this->request();
        $response->assertStatus(429);
        $this->assertLessThanOrEqual(60, $response->json('retry_after'));
        $this->assertGreaterThanOrEqual(1, $response->json('retry_after'));
        $this->assertSame((string) $response->json('retry_after'), $response->headers->get('Retry-After'));
    }

    public function test_the_wait_is_independent_of_the_application_and_database_timezone(): void
    {
        $this->accept();
        foreach (['UTC', 'Asia/Damascus', 'America/Los_Angeles', 'Pacific/Kiritimati'] as $tz) {
            config(['app.timezone' => $tz]);
            date_default_timezone_set($tz);
            Otp::query()->delete();
            $r = $this->request();
            $this->assertSame(200, $r->status(), $tz.' '.$r->getContent());
            $this->travel(20)->seconds();
            $this->assertCooldown($this->request(), 40, PhoneOtpService::SOURCE_RESEND);
            $this->travel(61)->seconds();   // clears the route's per-minute throttle
        }
        date_default_timezone_set('UTC');
    }

    public function test_seconds_until_is_a_pure_clamped_difference(): void
    {
        $now = Carbon::create(2026, 12, 6, 12, 0, 0, 'UTC');
        $this->assertSame(0, PhoneOtpService::secondsUntil($now->copy()->subSeconds(5), $now, 60));
        $this->assertSame(0, PhoneOtpService::secondsUntil($now->copy(), $now, 60));
        $this->assertSame(30, PhoneOtpService::secondsUntil($now->copy()->addSeconds(30), $now, 60));
        $this->assertSame(60, PhoneOtpService::secondsUntil($now->copy()->addSeconds(2313), $now, 60), 'Capped.');
        $this->assertSame(30, PhoneOtpService::secondsUntil($now->copy()->setTimezone('Asia/Damascus')->addSeconds(30), $now->copy()->setTimezone('America/New_York'), 60));
    }

    public function test_the_provider_mirror_wait_is_reported_with_its_source(): void
    {
        $this->accept();
        $this->request()->assertOk();
        $this->travel(61)->seconds();
        $this->request()->assertOk();          // 2nd send: the provider will need 60 s
        $this->travel(61)->seconds();
        $this->request()->assertOk();          // 3rd send: 120 s
        $this->travel(61)->seconds();          // our 60 s are over, LightOTP's 120 s are not
        $this->assertCooldown($this->request(), 59, PhoneOtpService::SOURCE_PROVIDER_MIRROR);
        $this->assertSame(3, $this->sendCount(), 'Refused locally; nothing sent.');
    }

    public function test_a_long_provider_chain_is_a_provider_wait_not_a_resend_cooldown(): void
    {
        $this->accept();
        // The 8th send of a chain: LightOTP waits 3840 s. 1527 s after it the app sees 2313 s.
        config(['otp.max_sends' => 100]);
        for ($i = 0; $i < 7; $i++) {
            $r = $this->request();
            $this->assertSame(200, $r->status(), $i.' '.$r->getContent());
            $this->travel(max(61, 30 * (2 ** $i) + 1))->seconds();
        }
        $this->request()->assertOk();                       // 8th
        $this->travel(1527)->seconds();
        $response = $this->request();
        $this->assertCooldown($response, 2313, PhoneOtpService::SOURCE_PROVIDER_MIRROR);
        $this->assertNotSame(PhoneOtpService::SOURCE_RESEND, $response->json('retry_after_source'));
    }

    public function test_a_provider_imposed_cooldown_is_returned_as_is(): void
    {
        Http::fake(['api.lightotp.com/SendMessage' => Http::response(['errorMessage' => 'Please wait 00:38:33 before sending a new code to this number.'], 400)]);
        $this->assertCooldown($this->request(), 2313, PhoneOtpService::SOURCE_PROVIDER);
        $this->assertSame(1, $this->sendCount());
    }

    public function test_a_provider_rate_limit_passes_its_retry_after_header(): void
    {
        Http::fake(['api.lightotp.com/SendMessage' => Http::response([], 429, ['Retry-After' => '45'])]);
        $this->assertCooldown($this->request(), 45, PhoneOtpService::SOURCE_PROVIDER_RATE_LIMIT);
    }

    public function test_a_provider_rate_limit_without_a_header_has_no_invented_wait(): void
    {
        Http::fake(['api.lightotp.com/SendMessage' => Http::response([], 429)]);
        $this->request()->assertStatus(429)->assertJsonMissingPath('retry_after')->assertHeaderMissing('Retry-After');
    }

    public function test_the_send_limit_reports_the_time_until_the_window_frees(): void
    {
        $this->accept();
        config(['otp.max_sends' => 2, 'otp.resend_cooldown_seconds' => 0]);
        $this->request()->assertOk();
        $this->travel(61)->seconds();
        $this->request()->assertOk();
        $this->travel(121)->seconds();
        $response = $this->request();
        $response->assertStatus(429);
        $this->assertGreaterThanOrEqual(1, (int) $response->json('retry_after'));
        $this->assertSame((string) $response->json('retry_after'), $response->headers->get('Retry-After'));
    }

    public function test_the_channel_follows_the_real_delivery_channel(): void
    {
        $this->accept();
        $this->request()->assertOk()->assertJsonPath('data.channel', 'whatsapp');

        config(['waffrli.messaging.driver' => 'fake', 'waffrli.customer.otp_channel' => 'sms']);
        $this->travel(7)->hours();
        $this->request()->assertOk()->assertJsonPath('data.channel', 'sms');
    }

    public function test_the_envelope_and_existing_security_rules_are_unchanged(): void
    {
        $this->accept();
        $this->request()->assertOk()->assertJsonStructure(['data' => ['channel', 'expires_in', 'resend_in'], 'status', 'error', 'statusCode']);
        $sends = Http::recorded(fn ($r) => str_ends_with($r->url(), '/SendMessage'));
        $code = (string) $sends->last()[0]['otpCode'];
        $this->assertNotSame($code, (string) Otp::query()->latest('id')->value('code_hash'), 'Codes are stored hashed.');
        $this->postJson('/api/v1/customer/auth/otp/verify', ['phone' => self::PHONE, 'code' => '000000'])->assertStatus(422);
        $this->postJson('/api/v1/customer/auth/otp/verify', ['phone' => self::PHONE, 'code' => $code, 'device_id' => 'd'])->assertOk();
        $this->postJson('/api/v1/customer/auth/otp/verify', ['phone' => self::PHONE, 'code' => $code, 'device_id' => 'd'])->assertStatus(422);
    }

    public function test_success_answers_say_where_resend_in_comes_from(): void
    {
        $this->accept();
        $this->request()->assertOk()->assertJsonPath('data.resend_in', 60)->assertJsonPath('data.resend_in_source', PhoneOtpService::SOURCE_RESEND)
            ->assertJsonPath('data.expires_in', 600)->assertJsonPath('data.channel', 'whatsapp');
        $this->travel(61)->seconds();
        $this->request()->assertOk()->assertJsonPath('data.resend_in', 60);
        $this->travel(61)->seconds();
        $this->request()->assertOk()->assertJsonPath('data.resend_in', 120)->assertJsonPath('data.resend_in_source', PhoneOtpService::SOURCE_PROVIDER_MIRROR);
    }

    public function test_the_route_throttle_answers_with_retry_after_and_its_source(): void
    {
        $this->accept();
        $this->request()->assertOk();
        foreach (range(1, 2) as $i) {
            $this->request()->assertStatus(429);   // service cooldown, not yet the route limit
        }
        $response = $this->request();               // 4th within the minute: the per-phone route throttle (3/min)
        $response->assertStatus(429)->assertJsonPath('retry_after_source', 'route_throttle')->assertJsonPath('statusCode', 429);
        $this->assertGreaterThanOrEqual(1, $response->json('retry_after'));
        $this->assertLessThanOrEqual(60, $response->json('retry_after'));
        $this->assertSame((string) $response->json('retry_after'), $response->headers->get('Retry-After'));
    }

    public function test_the_provider_mirror_can_be_switched_off_without_hiding_the_providers_own_answer(): void
    {
        config(['otp.provider_mirror.enabled' => false]);
        $ok = ['id' => 'm', 'messageStatus' => 'Pending'];
        Http::fake(['api.lightotp.com/SendMessage' => Http::sequence()->push($ok)->push($ok)->push($ok)
            ->push(['errorMessage' => 'Please wait 00:02:00 before sending a new code to this number.'], 400)]);
        foreach (range(1, 3) as $i) {
            $this->request()->assertOk()->assertJsonPath('data.resend_in', 60);
            $this->travel(61)->seconds();
        }
        // The provider still has the last word, passed through unchanged.
        $this->assertCooldown($this->request(), 120, PhoneOtpService::SOURCE_PROVIDER);
    }

    public function test_the_mirror_cap_lowers_the_longest_local_wait(): void
    {
        config(['otp.provider_mirror.cap_seconds' => 90]);
        $this->assertSame(60, PhoneOtpService::providerWaitAfter(2));
        $this->assertSame(90, PhoneOtpService::providerWaitAfter(3));
        $this->assertSame(90, PhoneOtpService::providerWaitAfter(12));
        $this->assertSame(0, PhoneOtpService::providerWaitAfter(0));
    }
}
