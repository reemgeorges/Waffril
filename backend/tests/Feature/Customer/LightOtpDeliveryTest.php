<?php

namespace Tests\Feature\Customer;

use App\Models\Otp;
use App\Providers\AppServiceProvider;
use App\Services\Customer\Auth\PhoneOtpService;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * WAFFRLI (2026-12-05) — WhatsApp OTP delivery through LightOTP. Every
 * provider call is answered by Http::fake(); stray requests are refused, so
 * no test can reach the real service or spend balance.
 */
class LightOtpDeliveryTest extends CustomerTestCase
{
    protected bool $seedDemo = false;

    protected const KEY = 'test-only-lightotp-key-0123456789';

    protected const PHONE = '+963938764750';

    /** @var list<array{level: string, text: string}> */
    protected array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'waffrli.messaging.driver' => 'lightotp',
            'waffrli.messaging.lightotp' => [
                'base_url' => 'https://api.lightotp.com', 'api_key' => self::KEY, 'language' => 'ar', 'error_language' => 'en',
                'connect_timeout' => 2, 'timeout' => 3, 'retries' => 1, 'retry_delay_ms' => 0,
            ],
        ]);
        Http::preventStrayRequests();
        Event::listen(MessageLogged::class, function (MessageLogged $event) {
            $this->logged[] = ['level' => $event->level, 'text' => $event->message.' '.json_encode($event->context)];
        });
    }

    protected function accept(string $status = 'Pending'): void
    {
        $n = 0;
        Http::fake(['api.lightotp.com/SendMessage' => function () use (&$n, $status) {
            $n++;

            return Http::response(['id' => "msg-{$n}", 'messageStatus' => $status]);
        }]);
    }

    protected function request(string $phone = self::PHONE, array $extra = [])
    {
        return $this->postJson('/api/v1/customer/auth/otp/request', ['phone' => $phone] + $extra);
    }

    /** @return list<Request> */
    protected function sends(): array
    {
        return Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/SendMessage'))->map(fn ($pair) => $pair[0])->values()->all();
    }

    protected function lastCode(): string
    {
        $sends = $this->sends();

        return (string) end($sends)['otpCode'];
    }

    protected function assertNoSecretsLogged(array $codes): void
    {
        $all = implode("\n", array_column($this->logged, 'text'));
        $this->assertStringNotContainsString(self::KEY, $all, 'The API key is never logged.');
        $this->assertStringNotContainsString(self::PHONE, $all, 'The phone is never logged in full.');
        foreach (array_filter($codes) as $code) {
            $this->assertDoesNotMatchRegularExpression('/(?<!\d)'.preg_quote($code, '/').'(?!\d)/', $all, 'The OTP is never logged.');
        }
    }

    public function test_send_and_verify_through_lightotp(): void
    {
        $this->accept();

        $response = $this->request('0938 764 750')->assertOk()
            ->assertJsonPath('data.channel', 'whatsapp')->assertJsonPath('data.expires_in', 600)->assertJsonPath('data.resend_in', 60)
            ->assertJsonStructure(['data' => ['message', 'channel', 'expires_in', 'resend_in'], 'status', 'error', 'statusCode'])
            ->assertJsonMissingPath('data.code');

        $this->assertCount(1, $this->sends());
        $sent = $this->sends()[0];
        $code = (string) $sent['otpCode'];
        $this->assertSame('https://api.lightotp.com/SendMessage', $sent->url());
        $this->assertSame('POST', $sent->method());
        $this->assertSame(self::KEY, $sent->header('X-Api-Key')[0]);
        $this->assertStringStartsWith('application/json', $sent->header('Content-Type')[0]);
        $this->assertSame('en', $sent->header('Accept-Language')[0]);
        $this->assertSame(['otpCode', 'toPhoneE164', 'languageCode', 'idempotencyKey'], array_keys($sent->data()));
        $this->assertSame(self::PHONE, $sent['toPhoneE164']);
        $this->assertSame('ar', $sent['languageCode']);
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $sent['idempotencyKey']);

        // Nothing secret in the answer.
        $this->assertStringNotContainsString($code, $response->getContent());
        $this->assertStringNotContainsString(self::KEY, $response->getContent());

        $otp = Otp::query()->latest('id')->firstOrFail();
        $this->assertSame('lightotp', $otp->delivery_provider);
        $this->assertSame('msg-1', $otp->provider_message_id);
        $this->assertSame('Pending', $otp->provider_status);
        $this->assertSame('whatsapp', $otp->channel);
        $this->assertSame($sent['idempotencyKey'], $otp->delivery_idempotency_key);
        $this->assertNotNull($otp->delivered_at);
        // Only a bcrypt hash is stored, never the code or the phone.
        $this->assertNotSame($code, $otp->code_hash);
        $this->assertStringNotContainsString($code, (string) $otp->code_hash);
        $this->assertTrue(Hash::check($code, $otp->code_hash));
        $this->assertStringNotContainsString(self::PHONE, json_encode($otp->getAttributes()));
        $this->assertArrayNotHasKey('delivery_idempotency_key', $otp->toArray());

        // Verification stays in Laravel: wrong code, right code, replay.
        $wrong = $code === '000000' ? '111111' : '000000';
        $this->postJson('/api/v1/customer/auth/otp/verify', ['phone' => self::PHONE, 'code' => $wrong])->assertStatus(422);
        $this->postJson('/api/v1/customer/auth/otp/verify', ['phone' => '938764750', 'code' => $code])->assertOk()
            ->assertJsonPath('data.status', 'registration_required');
        $this->postJson('/api/v1/customer/auth/otp/verify', ['phone' => self::PHONE, 'code' => $code])->assertStatus(422);
        $this->assertCount(1, $this->sends(), 'Verification never calls LightOTP.');

        $this->assertNoSecretsLogged([$code]);
    }

    public function test_registration_completes_after_a_lightotp_code(): void
    {
        $this->accept();
        $this->request()->assertOk();
        $token = $this->postJson('/api/v1/customer/auth/otp/verify', ['phone' => self::PHONE, 'code' => $this->lastCode()])
            ->assertOk()->json('data.registration_token');
        $this->postJson('/api/v1/customer/auth/register', ['registration_token' => $token, 'first_name' => 'Rana', 'last_name' => 'Saad', 'device_id' => 'phone-a'])
            ->assertOk()->assertJsonPath('data.status', 'registered')->assertJsonPath('data.user.phone', self::PHONE);

        // Existing account: the next login code logs in.
        $this->clearOtpLimits();
        $this->request()->assertOk();
        $this->postJson('/api/v1/customer/auth/otp/verify', ['phone' => self::PHONE, 'code' => $this->lastCode(), 'device_id' => 'phone-a'])
            ->assertOk()->assertJsonPath('data.status', 'logged_in');
    }

    public function test_resend_gets_a_new_code_and_key_and_follows_the_lightotp_cooldown(): void
    {
        $this->accept();
        $this->request()->assertOk()->assertJsonPath('data.resend_in', 60);   // 1st send: provider needs 30 s, ours 60 s
        $first = $this->lastCode();

        $this->request()->assertStatus(429);                                 // our 60 s cooldown
        $this->travel(61)->seconds();
        $this->request()->assertOk()->assertJsonPath('data.resend_in', 60);   // 2nd send: provider needs 60 s
        $second = $this->lastCode();

        $keys = array_map(fn (Request $r) => $r['idempotencyKey'], $this->sends());
        $this->assertCount(2, array_unique($keys), 'Every new OTP gets a new idempotency key.');
        $this->postJson('/api/v1/customer/auth/otp/verify', ['phone' => self::PHONE, 'code' => $first])->assertStatus($first === $second ? 200 : 422);

        $this->travel(61)->seconds();
        $this->request()->assertOk()->assertJsonPath('data.resend_in', 120); // 3rd send: provider needs 120 s

        // 61 s later our own cooldown is over but LightOTP's 120 s is not: refused locally, nothing sent.
        $this->travel(61)->seconds();
        $this->request()->assertStatus(429)->assertJsonPath('error', __('messages.customer.otp_cooldown', ['seconds' => 59]));
        $this->assertCount(3, $this->sends());

        $this->travel(60)->seconds();
        $this->request()->assertOk()->assertJsonPath('data.resend_in', 240); // 4th send: 240 s

        // Six quiet hours reset the schedule.
        $this->travel(6)->hours();
        $this->travel(1)->minutes();
        $this->request()->assertOk()->assertJsonPath('data.resend_in', 60);
    }

    public function test_the_cooldown_spans_purposes_and_ignores_failed_sends(): void
    {
        Http::fake(['api.lightotp.com/SendMessage' => Http::sequence()
            ->push(['id' => 'm1', 'messageStatus' => 'Failed'])
            ->push(['id' => 'm2', 'messageStatus' => 'Pending'])
            ->push(['id' => 'm3', 'messageStatus' => 'Pending'])]);

        $this->request()->assertStatus(503);                       // failed: does not count
        $this->travel(61)->seconds();
        $this->request()->assertOk()->assertJsonPath('data.resend_in', 60); // counted as the 1st send

        // Same number, other purpose (recovery of a deleted account): the chain is per number.
        $service = app(PhoneOtpService::class);
        $this->travel(31)->seconds();
        $result = $service->issue(self::PHONE, PhoneOtpService::PURPOSE_RECOVERY, null);
        $this->assertSame(60, $result['resend_in'], '2nd send of the chain -> 60 s.');
    }

    public function test_timeouts_are_retried_with_the_same_key_and_payload(): void
    {
        Http::fake(['api.lightotp.com/SendMessage' => Http::sequence()
            ->pushFailedConnection()
            ->push(['id' => 'm-retry', 'messageStatus' => 'Sent'])]);
        $this->request()->assertOk();
        [$a, $b] = $this->sends();
        $this->assertSame($a->data(), $b->data(), 'Same body, same idempotency key.');
        $this->assertSame('Sent', Otp::query()->latest('id')->value('provider_status'));
    }

    public function test_server_errors_are_retried_with_the_same_key_and_payload(): void
    {
        Http::fake(['api.lightotp.com/SendMessage' => Http::sequence()
            ->push(['errorMessage' => 'InternalServerError'], 500)
            ->push(['id' => 'm-5xx', 'messageStatus' => 'Pending'])]);
        $this->request()->assertOk();
        $sends = $this->sends();
        $this->assertCount(2, $sends);
        $this->assertSame($sends[0]->data(), $sends[1]->data());
    }

    public function test_a_lasting_timeout_answers_503_and_invalidates_the_code(): void
    {
        Http::fake(['api.lightotp.com/SendMessage' => Http::sequence()->pushFailedConnection()->pushFailedConnection()]);
        $this->request()->assertStatus(503);
        $this->assertCount(2, $this->sends(), 'One retry only.');
        $otp = Otp::query()->latest('id')->firstOrFail();
        $this->assertNotNull($otp->invalidated_at);
        $this->assertNotNull($otp->delivery_failed_at);
        $this->assertSame('lightotp OTP delivery failed: timeout', $otp->last_delivery_error);
    }

    public function test_rate_limit_429_is_not_retried(): void
    {
        Http::fake(['api.lightotp.com/SendMessage' => Http::response([], 429, ['Retry-After' => '30'])]);
        $this->request()->assertStatus(429)->assertJsonPath('error', __('messages.customer.otp_rate_limited'));
        $this->assertCount(1, $this->sends());
    }

    public function test_a_failed_message_status_is_a_failed_send(): void
    {
        $this->accept('Failed');
        $this->request()->assertStatus(503)->assertJsonPath('error', __('messages.customer.otp_delivery_failed'));
        $this->assertCount(1, $this->sends(), 'A Failed answer is final for its key: not retried.');
        $otp = Otp::query()->latest('id')->firstOrFail();
        $this->assertNotNull($otp->invalidated_at);
        $this->assertSame('m-1', 'm-'.substr((string) $otp->provider_message_id, 4));
        $this->assertStringContainsString('message_failed', (string) $otp->last_delivery_error);
        $this->postJson('/api/v1/customer/auth/otp/verify', ['phone' => self::PHONE, 'code' => $this->lastCode()])->assertStatus(422);
    }

    public static function documentedErrors(): array
    {
        return [
            'ApiKeyIsRequired' => ['ApiKeyIsRequired', 400, 503, 'invalid_api_key', 'critical'],
            'ApiKeyNotFound' => ['ApiKeyNotFound', 404, 503, 'invalid_api_key', 'critical'],
            'ApiKeyExpired' => ['ApiKeyExpired', 400, 503, 'invalid_api_key', 'critical'],
            'OTPCodeIsRequired' => ['OTPCodeIsRequired', 400, 503, 'invalid_request', 'critical'],
            'OTPCodeLength' => ['OTPCodeLengthMustBeLessThanOrEqualTo8', 400, 503, 'invalid_request', 'critical'],
            'OTPCodeChars' => ['OTPCodeMustContainOnlyLettersOrDigits', 400, 503, 'invalid_request', 'critical'],
            'DestinationRequired' => ['DestinationPhoneNumberIsRequired', 400, 503, 'invalid_request', 'critical'],
            'InvalidphoneNumber' => ['InvalidphoneNumber', 400, 422, 'invalid_phone', 'warning'],
            'PhoneEmpty' => ['PhoneNumberCanNotBeEmpty', 400, 503, 'invalid_request', 'critical'],
            'InsufficientBalance' => ['InsufficientBalance', 400, 503, 'insufficient_balance', 'critical'],
            'SenderNumberNotFound' => ['SenderNumberNotFound', 404, 503, 'sender_not_assigned', 'critical'],
            'TemplateNotFound' => ['TemplateNotFound', 404, 503, 'template_not_found', 'critical'],
            'InternalServerError' => ['InternalServerError', 500, 503, 'provider_unavailable', 'warning'],
            'unknown 400' => ['SomethingNew', 400, 503, 'unexpected_response', 'critical'],
        ];
    }

    #[DataProvider('documentedErrors')]
    public function test_documented_error_codes(string $code, int $http, int $apiStatus, string $reason, string $level): void
    {
        Http::fake(['api.lightotp.com/SendMessage' => Http::response(['errorMessage' => $code], $http)]);
        $response = $this->request()->assertStatus($apiStatus);

        $otp = Otp::query()->latest('id')->firstOrFail();
        $this->assertNotNull($otp->invalidated_at);
        $this->assertStringContainsString($reason, (string) $otp->last_delivery_error);
        $this->assertStringNotContainsString($code, $response->getContent(), 'Provider codes are not shown to customers.');
        $this->assertNotEmpty(array_filter($this->logged, fn ($l) => $l['level'] === $level && str_contains($l['text'], $reason)), "Logged as {$level}.");
        $this->assertNoSecretsLogged([(string) $this->sends()[0]['otpCode']]);
    }

    public function test_the_provider_cooldown_answer_becomes_otp_cooldown_with_the_remaining_time(): void
    {
        Http::fake(['api.lightotp.com/SendMessage' => Http::response(['errorMessage' => 'Please wait 00:01:30 before sending a new code to this number.'], 400)]);
        $this->request()->assertStatus(429)->assertJsonPath('error', __('messages.customer.otp_cooldown', ['seconds' => 90]));
        $this->assertCount(1, $this->sends());
        $this->assertSame('lightotp OTP delivery failed: cooldown (HTTP 400)', Otp::query()->latest('id')->value('last_delivery_error'),
            'Free provider text is never stored.');
    }

    public function test_a_cooldown_answer_without_a_readable_time_is_a_plain_rate_limit(): void
    {
        Http::fake(['api.lightotp.com/SendMessage' => Http::response(['errorMessage' => 'Please wait before trying again.'], 400)]);
        $this->request()->assertStatus(429)->assertJsonPath('error', __('messages.customer.otp_rate_limited'));
    }

    public function test_nothing_is_sent_when_lightotp_is_not_configured(): void
    {
        Http::fake();
        config(['waffrli.messaging.lightotp.api_key' => '']);
        $this->request()->assertStatus(503);
        Http::assertNothingSent();
        $this->assertNotEmpty(array_filter($this->logged, fn ($l) => $l['level'] === 'critical' && str_contains($l['text'], 'not_configured')));

        $this->clearOtpLimits();
        config(['waffrli.messaging.lightotp.api_key' => self::KEY, 'waffrli.messaging.lightotp.base_url' => 'http://api.lightotp.com']);
        $this->request()->assertStatus(503);
        Http::assertNothingSent();
    }

    public function test_a_code_longer_than_eight_characters_is_never_sent(): void
    {
        Http::fake();
        config(['otp.code_length' => 9]);
        $this->request()->assertStatus(503);
        Http::assertNothingSent();
    }

    public static function phoneFormats(): array
    {
        return [
            'national' => ['938764750', []],
            'leading zero' => ['0938764750', []],
            'spaces' => ['0938 764 750', []],
            'with country code, no plus' => ['963938764750', []],
            'plus' => ['+963 938-764-750', []],
            '00 prefix' => ['00963938764750', []],
            'arabic digits' => ['٠٩٣٨٧٦٤٧٥٠', []],
            'explicit country_code' => ['0938764750', ['country_code' => '+963']],
        ];
    }

    #[DataProvider('phoneFormats')]
    public function test_phone_formats_are_sent_as_e164(string $input, array $extra): void
    {
        $this->accept();
        $this->request($input, $extra)->assertOk();
        $this->assertSame(self::PHONE, $this->sends()[0]['toPhoneE164']);
    }

    public function test_invalid_phones_are_refused_before_any_send(): void
    {
        Http::fake();
        foreach (['93876475', '+963112345678', 'abc', '', '+963938764750123'] as $phone) {
            $this->request($phone)->assertStatus(400);
            $this->travel(13)->seconds(); // stay under the route's 5/min per-IP limit
        }
        $this->request('0938764750', ['country_code' => 'xx'])->assertStatus(400);
        Http::assertNothingSent();
    }

    public function test_no_public_route_reaches_lightotp_directly(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())->map(fn ($r) => $r->uri().' '.($r->getActionName()))->implode("\n");
        $this->assertStringNotContainsStringIgnoringCase('lightotp', $routes);
        $this->assertStringNotContainsStringIgnoringCase('OtpStatus', $routes);
    }

    public function test_otp_check_command_hides_the_key(): void
    {
        Http::fake();
        $this->artisan('waffrli:otp-check')->assertSuccessful()
            ->expectsOutputToContain('value hidden')->doesntExpectOutputToContain(self::KEY);

        config(['waffrli.messaging.lightotp.api_key' => '']);
        $this->artisan('waffrli:otp-check')->assertFailed();

        config(['waffrli.messaging.lightotp.api_key' => self::KEY, 'otp.code_length' => 9]);
        $this->artisan('waffrli:otp-check')->assertFailed();
        Http::assertNothingSent();
    }

    public function test_otp_status_command_shows_the_delivery_state_masked(): void
    {
        $this->accept();
        $this->request()->assertOk();
        $otp = Otp::query()->latest('id')->firstOrFail();

        Http::fake(['api.lightotp.com/CheckMessageStatus' => Http::response([
            'id' => 'msg-1', 'messageStatus' => 'Delivered', 'toPhoneE164' => self::PHONE, 'createdAt' => '2026-12-05T10:00:00Z',
            'failureCode' => null, 'failureTitle' => null, 'failureReason' => null, 'failedAt' => null,
        ])]);

        $this->artisan('waffrli:otp-status', ['otp' => (string) $otp->id, '--save' => true])->assertSuccessful()
            ->expectsOutputToContain('+963*****4750')->expectsOutputToContain('Delivered')
            ->doesntExpectOutputToContain(self::PHONE)->doesntExpectOutputToContain(self::KEY);

        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.lightotp.com/CheckMessageStatus' && $r->data() === ['id' => 'msg-1']
            && $r->header('X-Api-Key')[0] === self::KEY);
        $this->assertSame('Delivered', $otp->fresh()->provider_status);

        $this->artisan('waffrli:otp-status', ['otp' => '999999'])->assertFailed();
    }

    public function test_the_route_rate_limiter_keys_on_the_normalized_phone(): void
    {
        $key = fn (array $input) => AppServiceProvider::otpPhoneKey(\Illuminate\Http\Request::create('/', 'POST', $input));
        $this->assertSame(self::PHONE, $key(['phone' => '0938 764 750']));
        $this->assertSame(self::PHONE, $key(['phone' => '938764750']));
        $this->assertSame(self::PHONE, $key(['phone' => '00963938764750']));
        $this->assertSame(self::PHONE, $key(['phone' => '0938764750', 'country_code' => '963']));
        $this->assertSame('', $key(['phone' => ['x']]));
    }
}
