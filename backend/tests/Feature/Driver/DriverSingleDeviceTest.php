<?php

namespace Tests\Feature\Driver;

use App\Events\Realtime\DeliveryOfferChanged;
use App\Events\Realtime\OrderStatusChanged;
use App\Models\Admin;
use App\Models\DeviceToken;
use App\Models\Driver;
use App\Models\DriverSession;
use App\Models\DriverSessionTakeover;
use App\Models\Order;
use App\Services\Platform\PlatformSettingsService;
use App\Support\Broadcasting\RecordingBroadcaster;
use App\Support\Settings\PlatformSettings;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\Demo\DemoPeopleSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Customer\CustomerTestCase;

/** WAFFRLI (2026-12-29) — one signed-in device per driver: conflict, takeover, and what the old device can no longer do. */
class DriverSingleDeviceTest extends CustomerTestCase
{
    private const PASSWORD = 'test-only-password-1';

    private const PHONE_A = 'installation-aaaa-0001';

    private const PHONE_B = 'installation-bbbb-0002';

    private Driver $driver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->driver = DemoPeopleSeeder::driver(1); // delivers DEMO-0031
        $this->driver->forceFill(['password' => self::PASSWORD])->save();
    }

    private function login(?string $installation, string $password = self::PASSWORD, string $locale = 'ar'): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->travel(61)->seconds(); // the login limit is 5 per minute

        return $this->withHeaders(['Accept-Language' => $locale, 'Authorization' => ''])->postJson('/api/v1/driver/login', array_filter([
            'phone' => $this->driver->phone, 'password' => $password, 'device_name' => 'Phone', 'installation_id' => $installation]));
    }

    private function takeOver(?string $takeover, string $installation): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Accept-Language' => 'ar', 'Authorization' => ''])->postJson('/api/v1/driver/login/takeover', ['takeover_token' => $takeover, 'installation_id' => $installation, 'device_name' => 'New phone']);
    }

    private function registerPush(string $token, string $installation): void
    {
        $this->api($token)->postJson('/api/v1/driver/device-tokens', ['token' => 'fcm-test-token-'.str_repeat('x', 20).$installation, 'platform' => 'android', 'device_id' => $installation])->assertSuccessful();
    }

    private function pushDevices(): array
    {
        return DeviceToken::query()->where('tokenable_type', $this->driver->getMorphClass())->where('tokenable_id', $this->driver->id)
            ->deliverable($this->driver->getMorphClass())->pluck('device_id')->all();
    }

    private function channelAuth(string $token, string $channel): TestResponse
    {
        return $this->api($token)->postJson('/api/v1/driver/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => $channel]);
    }

    /** Everything about the driver's work and money, to prove that moving the session changes none of it. */
    private function work(): string
    {
        $tables = ['orders', 'order_payments', 'driver_trips', 'driver_cash_settlements', 'delivery_offers', 'restaurant_payment_claims', 'branch_products'];

        return json_encode([collect($tables)->mapWithKeys(fn ($t) => [$t => DB::table($t)->orderBy('id')->get()]), DB::table('drivers')->orderBy('id')->get()]);
    }

    public function test_first_login_and_same_device_login_never_ask(): void
    {
        $first = $this->login(self::PHONE_A)->assertOk()->assertJsonPath('data.session.device_bound', true);
        $this->registerPush($first->json('data.token'), self::PHONE_A);
        $second = $this->login(self::PHONE_A)->assertOk();

        $this->api($first->json('data.token'))->getJson('/api/v1/driver/me')->assertUnauthorized()->assertJsonMissingPath('error_code');
        $this->api($second->json('data.token'))->getJson('/api/v1/driver/me')->assertOk()
            ->assertJsonPath('data.session.realtime_channel', $second->json('data.session.realtime_channel'));
        $this->assertSame([self::PHONE_A], $this->pushDevices(), 'The push registration follows the new session.');
        $this->assertSame([1, 1], [$this->driver->tokens()->count(), DriverSession::where('active_driver_id', $this->driver->id)->count()]);
    }

    public function test_another_device_is_asked_and_cancelling_changes_nothing(): void
    {
        $old = $this->login(self::PHONE_A)->json('data.token');
        $this->registerPush($old, self::PHONE_A);

        // The password is checked first: a wrong one never tells that a session exists.
        $this->login(self::PHONE_B, 'wrong-password')->assertUnauthorized()->assertJsonMissingPath('error_code');
        $conflict = $this->login(self::PHONE_B)->assertStatus(409)
            ->assertJsonPath('error_code', 'driver_active_session_exists')->assertJsonPath('status', false)
            ->assertJsonPath('error', 'حسابك مسجل الدخول على جهاز آخر. هل تريد تسجيل الخروج من الجهاز السابق والمتابعة على هذا الجهاز؟')
            ->assertJsonPath('data.takeover.expires_in_seconds', 180);
        $this->assertSame(64, strlen($conflict->json('data.takeover.token')));
        $this->assertStringNotContainsString($conflict->json('data.takeover.token'), DriverSessionTakeover::query()->get()->makeVisible('challenge_hash')->toJson(), 'Only the hash is stored.');
        $this->assertNull($conflict->json('data.token'));

        $this->api($old)->getJson('/api/v1/driver/me')->assertOk();
        $this->assertSame([[self::PHONE_A], 1], [$this->pushDevices(), $this->driver->tokens()->count()]);
    }

    public function test_confirming_moves_the_session_and_locks_the_old_device_out(): void
    {
        config(['broadcasting.default' => 'recording']);
        $a = $this->login(self::PHONE_A)->json('data');
        $this->registerPush($a['token'], self::PHONE_A);
        $this->channelAuth($a['token'], $a['session']['realtime_channel'])->assertOk();
        $takeover = $this->login(self::PHONE_B)->json('data.takeover.token');
        $before = $this->work();
        RecordingBroadcaster::reset();

        $b = $this->takeOver($takeover, self::PHONE_B)->assertOk()->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonPath('data.driver.id', $this->driver->id)->json('data');
        $this->assertSame($before, $this->work(), 'Orders, trips, payments, stock and the driver row are untouched.');

        // The old device: told once on its own channel, then refused everywhere with the reason.
        $told = collect(RecordingBroadcaster::$sent)->firstWhere('event', 'driver.session_replaced');
        $this->assertSame([$a['session']['realtime_channel']], $told['channels']);
        $replaced = 'تم تسجيل الدخول إلى حسابك من جهاز آخر، لذلك تم تسجيل خروجك من هذا الجهاز.';
        foreach ([['getJson', 'me', []], ['getJson', 'orders/active', []], ['postJson', 'location', ['lat' => 33.5, 'lng' => 36.3]], ['postJson', 'device-tokens', ['token' => str_repeat('y', 40), 'platform' => 'android']]] as [$method, $path, $body]) {
            $this->api($a['token'])->withHeader('Accept-Language', 'ar')->{$method}('/api/v1/driver/'.$path, ...($method === 'getJson' ? [] : [$body]))
                ->assertUnauthorized()->assertJsonPath('error_code', 'driver_session_replaced')->assertJsonPath('error', $replaced);
        }
        $this->channelAuth($a['token'], $a['session']['realtime_channel'])->assertUnauthorized();
        $this->assertSame([], $this->pushDevices());

        // The new device works, on a channel of its own.
        $this->registerPush($b['token'], self::PHONE_B);
        $this->assertSame([self::PHONE_B], $this->pushDevices());
        $this->assertNotSame($a['session']['realtime_channel'], $b['session']['realtime_channel']);
        $this->channelAuth($b['token'], $b['session']['realtime_channel'])->assertOk();
        $this->channelAuth($b['token'], $a['session']['realtime_channel'])->assertForbidden();
        $this->channelAuth($b['token'], 'private-driver.'.$this->driver->id)->assertForbidden();
        $this->api($b['token'])->getJson('/api/v1/driver/orders/active')->assertOk()->assertJsonFragment(['order_number' => 'DEMO-0031']);

        // A socket the old device still holds open hears nothing: events go to the new channel only.
        RecordingBroadcaster::reset();
        $order = Order::where('order_number', 'DEMO-0031')->firstOrFail();
        broadcast(OrderStatusChanged::fromTransition($order, 'accepted', null));
        broadcast(new DeliveryOfferChanged('offer.created', 1, $this->driver->id, $order->id, 'pending', null, now()->toIso8601String()));
        $this->assertCount(2, RecordingBroadcaster::$sent);
        foreach (RecordingBroadcaster::$sent as $event) {
            $this->assertContains($b['session']['realtime_channel'], $event['channels']);
            $this->assertNotContains($a['session']['realtime_channel'], $event['channels']);
            $this->assertNotContains('private-driver.'.$this->driver->id, $event['channels']);
        }
        $this->assertSame(substr($b['session']['realtime_channel'], 8), $this->driver->receivesBroadcastNotificationsOn());
        $this->channelAuth($b['token'], 'private-order.'.$order->id)->assertForbidden();
    }

    public function test_the_takeover_is_single_use_short_lived_and_tied_to_the_device(): void
    {
        $a = $this->login(self::PHONE_A)->json('data.token');
        $invalid = fn (TestResponse $r) => $r->assertStatus(422)->assertJsonPath('error_code', 'driver_takeover_invalid');

        $invalid($this->takeOver(Str::random(64), self::PHONE_B));
        // Another installation cannot use it, and trying burns it.
        $stolen = $this->login(self::PHONE_B)->json('data.takeover.token');
        $invalid($this->takeOver($stolen, 'installation-cccc-0003'));
        $invalid($this->takeOver($stolen, self::PHONE_B));
        // Expired.
        $late = $this->login(self::PHONE_B)->json('data.takeover.token');
        $this->travel(181)->seconds();
        $invalid($this->takeOver($late, self::PHONE_B));
        // Asking again replaces the earlier question.
        $first = $this->login(self::PHONE_B)->json('data.takeover.token');
        $latest = $this->login(self::PHONE_B)->json('data.takeover.token');
        $invalid($this->takeOver($first, self::PHONE_B));
        // A password change cancels the question.
        $this->driver->fresh()->forceFill(['password' => 'another-password-2'])->save();
        $invalid($this->takeOver($latest, self::PHONE_B));
        $this->driver->fresh()->forceFill(['password' => self::PASSWORD])->save();
        $this->api($a)->getJson('/api/v1/driver/me')->assertOk();

        // Used once.
        $good = $this->login(self::PHONE_B)->json('data.takeover.token');
        $this->takeOver($good, self::PHONE_B)->assertOk();
        $invalid($this->takeOver($good, self::PHONE_B));
        // A question asked before someone else signed in does not end that newer session.
        $asked = $this->login('installation-cccc-0003')->json('data.takeover.token');
        $other = $this->login(self::PHONE_A)->json('data.takeover.token');
        $this->takeOver($other, self::PHONE_A)->assertOk();
        $invalid($this->takeOver($asked, 'installation-cccc-0003'));
        $this->assertSame(1, $this->driver->tokens()->count());
    }

    public function test_a_disabled_account_cannot_take_over_and_gone_sessions_are_not_asked_about(): void
    {
        $this->login(self::PHONE_A)->assertOk();
        $takeover = $this->login(self::PHONE_B)->json('data.takeover.token');
        $this->driver->fresh()->forceFill(['is_active' => false])->save();
        $this->takeOver($takeover, self::PHONE_B)->assertForbidden()->assertJsonPath('error_code', 'account_inactive');
        $this->driver->fresh()->forceFill(['is_active' => true])->save();

        // Its token was removed (deactivation, password reset): no session to ask about, and nobody listens on its channel.
        $this->driver->tokens()->delete();
        $this->assertSame('driver.'.$this->driver->id, $this->driver->receivesBroadcastNotificationsOn());
        $this->login(self::PHONE_B)->assertOk();
        // An expired token does not count either.
        $this->driver->tokens()->update(['expires_at' => now()->subMinute()]);
        $token = $this->login(self::PHONE_A)->assertOk()->json('data.token');
        $this->api($token)->postJson('/api/v1/driver/logout', ['device_id' => self::PHONE_A])->assertOk();
        $this->login(self::PHONE_B)->assertOk();
        $this->assertSame(1, $this->driver->tokens()->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->count());
    }

    public function test_older_app_versions_keep_working_until_the_switch_is_on(): void
    {
        // Two old apps: exactly as before.
        $old = $this->login(null)->assertOk()->assertJsonPath('data.session.device_bound', false)->json('data.token');
        $this->login(null)->assertOk();
        $this->channelAuth($old, 'private-driver.'.$this->driver->id)->assertOk();

        // A new app asks about them; confirming ends all of them with the reason.
        $new = $this->takeOver($this->login(self::PHONE_B)->assertStatus(409)->json('data.takeover.token'), self::PHONE_B)->assertOk()->json('data.token');
        $this->api($old)->getJson('/api/v1/driver/me')->assertUnauthorized()->assertJsonPath('error_code', 'driver_session_replaced');
        // An old app cannot push out, or sit beside, a device-bound session.
        $this->login(null)->assertStatus(409)->assertJsonPath('error_code', 'driver_active_session_exists')->assertJsonPath('data.takeover', null);
        $this->api($new)->getJson('/api/v1/driver/me')->assertOk();
    }

    public function test_an_updated_app_links_its_session_and_its_earlier_push_device_is_recognised(): void
    {
        $old = $this->login(null)->json('data.token');
        $this->registerPush($old, self::PHONE_A);
        $channel = $this->api($old)->postJson('/api/v1/driver/session/bind', ['installation_id' => self::PHONE_A])->assertOk()
            ->assertJsonPath('data.session.device_bound', true)->json('data.session.realtime_channel');
        $this->api($old)->postJson('/api/v1/driver/session/bind', ['installation_id' => self::PHONE_A])->assertOk()->assertJsonPath('data.session.realtime_channel', $channel);
        $this->api($old)->postJson('/api/v1/driver/session/bind', ['installation_id' => self::PHONE_B])->assertStatus(409)->assertJsonPath('error_code', 'driver_session_installation_mismatch');
        $this->assertSame([self::PHONE_A], $this->pushDevices());

        // Signed in with the old version, updated, signs in again on the same phone: no question.
        $this->api($old)->postJson('/api/v1/driver/logout')->assertOk();
        $this->registerPush($this->login(null)->json('data.token'), self::PHONE_A);
        $this->login(self::PHONE_A)->assertOk();
    }

    public function test_the_required_switch_refuses_unlinked_sessions_only(): void
    {
        $old = $this->login(null)->json('data.token');
        $this->assertFalse(PlatformSettings::get('drivers.single_device_required'));
        $this->seed(AdminAccessSeeder::class);
        $admin = Admin::factory()->create(['is_active' => true]);
        $admin->assignRole(Admin::SUPER_ADMIN_ROLE);
        app(PlatformSettingsService::class)->save(['drivers.single_device_required' => true], $admin);

        $this->api($old)->getJson('/api/v1/driver/me')->assertForbidden()->assertJsonPath('error_code', 'driver_app_update_required');
        $this->login(null)->assertForbidden()->assertJsonPath('error_code', 'driver_app_update_required');
        $this->api($old)->postJson('/api/v1/driver/session/bind', ['installation_id' => self::PHONE_A])->assertOk();
        $this->api($old)->getJson('/api/v1/driver/me')->assertOk();
        $this->api($old)->postJson('/api/v1/driver/logout')->assertOk();
    }

    public function test_input_is_validated_and_nothing_secret_is_returned(): void
    {
        $this->login('short')->assertStatus(400);
        $this->takeOver('short', self::PHONE_B)->assertStatus(400);
        $body = $this->login(self::PHONE_A)->assertOk()->getContent();
        foreach (['installation', 'token_hash', 'channel_key', 'password'] as $secret) {
            $this->assertStringNotContainsString($secret, $body);
        }
    }
}
