<?php

namespace Tests\Feature\StoreApp;

use App\Models\DeviceToken;
use App\Models\StoreAccount;
use App\Services\StoreApp\StoreAccountService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * WAFFRLI (2026-12-26, phase 6) — sign-in, sessions, password, profile and
 * devices of a store account, and the walls between it and every other kind
 * of account.
 */
class StoreApiAccountTest extends StoreAppTestCase
{
    private function login(string $username, string $password, array $extra = [])
    {
        $this->app['auth']->forgetGuards();

        return $this->flushHeaders()->postJson('/api/v1/store/login', ['username' => $username, 'password' => $password] + $extra);
    }

    public function test_sign_in_answers_the_same_for_an_unknown_user_and_a_wrong_password(): void
    {
        Log::spy();
        $unknown = $this->login('nobody-here', 'whatever-password');
        $wrong = $this->login($this->manager->username, 'wrong-password');
        foreach ([$unknown, $wrong] as $response) {
            $response->assertStatus(401)->assertJsonPath('error_code', 'login_failed')->assertJsonPath('status', false)->assertJsonPath('data', null);
        }
        $this->assertSame($unknown->json('error'), $wrong->json('error'));
        Log::shouldNotHaveReceived('notice', fn ($message, $context = []) => str_contains(json_encode($context), 'password') || str_contains(json_encode($context), 'nobody-here'));

        $ok = $this->login('  '.strtoupper($this->manager->username).' ', self::PASSWORD, ['device_name' => 'Counter', 'device_id' => 'd-1'])->assertOk();
        $this->assertSame(['token', 'token_type', 'must_change_password', 'account'], array_keys($ok->json('data')));
        $this->assertStringNotContainsString('$2y$', $ok->getContent(), 'no hash in any answer');
        $token = $this->manager->tokens()->sole();
        $this->assertSame(['store', 'device:d-1'], $token->abilities);
        $this->assertNotContains('*', $token->abilities);
        $this->assertNotNull($this->manager->fresh()->last_login_at);
    }

    public function test_the_account_carries_the_stores_picture_wherever_it_is_returned(): void
    {
        $expected = ['id' => $this->store->id, 'name' => $this->store->name, 'logo_url' => null, 'logo_thumb_url' => null];
        $this->store->forceFill(['logo' => null, 'logo_thumb' => null])->saveQuietly();
        $token = $this->login($this->manager->username, self::PASSWORD)->assertOk()->assertJsonPath('data.account.store', $expected)->json('data.token');
        $this->api($token)->getJson('/api/v1/store/me')->assertOk()->assertJsonPath('data.account.store', $expected);

        $this->store->forceFill(['logo' => 'stores/a.webp'])->saveQuietly();
        $expected['logo_url'] = Storage::disk('public')->url('stores/a.webp');
        $this->api($token)->getJson('/api/v1/store/me')->assertOk()->assertJsonPath('data.account.store', $expected);

        $this->store->forceFill(['logo_thumb' => 'stores/thumbs/a.webp'])->saveQuietly();
        $expected['logo_thumb_url'] = Storage::disk('public')->url('stores/thumbs/a.webp');
        $this->login($this->manager->username, self::PASSWORD)->assertOk()->assertJsonPath('data.account.store', $expected);
        $this->api($token)->getJson('/api/v1/store/me')->assertOk()->assertJsonPath('data.account.store', $expected);
        $this->api($token)->patchJson('/api/v1/store/profile', ['language' => 'en'])->assertOk()->assertJsonPath('data.account.store', $expected);
        $this->api($token)->postJson('/api/v1/store/password', ['current_password' => self::PASSWORD, 'password' => 'My-own-password-1', 'password_confirmation' => 'My-own-password-1'])
            ->assertOk()->assertJsonPath('data.account.store', $expected);
    }

    public function test_a_temporary_password_opens_nothing_but_the_password_change(): void
    {
        $new = $this->account($this->store, 'employee', [], ['must_change_password' => true, 'password' => 'Temporary-1234']);
        $token = $this->login($new->username, 'Temporary-1234')->assertOk()->assertJsonPath('data.must_change_password', true)->json('data.token');

        $this->api($token)->getJson('/api/v1/store/me')->assertOk()->assertJsonPath('data.account.must_change_password', true);
        foreach (['dashboard', 'orders', 'branches', 'notifications', 'sessions', 'device-tokens'] as $path) {
            $this->api($token)->getJson('/api/v1/store/'.$path)->assertStatus(403)->assertJsonPath('error_code', 'password_change_required');
        }
        $change = fn (array $body) => $this->api($token)->postJson('/api/v1/store/password', $body);
        $change(['current_password' => 'nope', 'password' => 'My-own-password-1', 'password_confirmation' => 'My-own-password-1'])->assertStatus(422)->assertJsonPath('error_code', 'current_password_wrong');
        $change(['current_password' => 'Temporary-1234', 'password' => 'short1', 'password_confirmation' => 'short1'])->assertStatus(400);
        $change(['current_password' => 'Temporary-1234', 'password' => 'Temporary-1234', 'password_confirmation' => 'Temporary-1234'])->assertStatus(400);
        $change(['current_password' => 'Temporary-1234', 'password' => 'My-own-password-1', 'password_confirmation' => 'other'])->assertStatus(400);
        $change(['current_password' => 'Temporary-1234', 'password' => 'My-own-password-1', 'password_confirmation' => 'My-own-password-1'])->assertOk()->assertJsonPath('data.account.must_change_password', false);

        $this->api($token)->getJson('/api/v1/store/dashboard')->assertOk();
        $this->login($new->username, 'Temporary-1234')->assertStatus(401);
        $this->assertTrue(Hash::check('My-own-password-1', $new->fresh()->password));
    }

    public function test_a_blocked_account_is_refused_at_sign_in_and_on_its_next_request(): void
    {
        $token = $this->loginStore($this->manager);
        $cases = [
            'account_suspended' => [fn () => $this->manager->fresh()->forceFill(['suspended_at' => now()])->save(), fn () => $this->manager->fresh()->forceFill(['suspended_at' => null])->save()],
            'account_inactive' => [fn () => $this->manager->fresh()->forceFill(['is_active' => false])->save(), fn () => $this->manager->fresh()->forceFill(['is_active' => true])->save()],
            'store_app_disabled' => [fn () => $this->store->fresh()->forceFill(['store_app_enabled' => false])->save(), fn () => $this->store->fresh()->forceFill(['store_app_enabled' => true])->save()],
        ];
        foreach ($cases as $code => [$block, $unblock]) {
            $block();
            $this->api($token)->getJson('/api/v1/store/orders')->assertJsonPath('error_code', $code)->assertStatus(403);
            $this->login($this->manager->username, self::PASSWORD)->assertStatus(403)->assertJsonPath('error_code', $code);
            // The wrong password never reveals that the account exists or is blocked.
            $this->login($this->manager->username, 'wrong-password')->assertStatus(401)->assertJsonPath('error_code', 'login_failed');
            $unblock();
            $this->travel(1)->minutes();
        }
        $this->api($token)->getJson('/api/v1/store/orders')->assertOk();
    }

    public function test_tokens_of_other_accounts_are_not_accepted_and_a_store_token_opens_nothing_else(): void
    {
        $customer = $this->customer();
        $driver = $this->driver($this->city);
        $foreign = [
            $customer->createToken('t', ['*'])->plainTextToken,
            $driver->createToken('t', ['driver', '*'])->plainTextToken,
            $this->admin->createToken('t', ['*'])->plainTextToken,
            // A store token without the store ability is not a store session either.
            $this->manager->createToken('t', ['device:x'])->plainTextToken,
        ];
        foreach ($foreign as $token) {
            $this->api($token)->getJson('/api/v1/store/orders')->assertStatus(401);
        }
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/store/orders')->assertStatus(401);

        $token = $this->loginStore($this->manager);
        foreach (['customer/orders', 'customer/profile', 'driver/orders', 'driver/me', 'orders'] as $path) {
            $status = $this->api($token)->getJson('/api/v1/'.$path)->status();
            $this->assertContains($status, [401, 403, 404], $path.' answered '.$status);
        }
    }

    public function test_sessions_are_listed_ended_and_take_their_device_with_them(): void
    {
        $tablet = $this->loginStore($this->manager, 'tablet');
        $phone = $this->loginStore($this->manager, 'phone');
        $register = fn (string $token, string $device) => $this->api($token)->postJson('/api/v1/store/device-tokens', ['token' => 'fcm-'.str_repeat('x', 30).$device, 'platform' => 'android', 'device_id' => $device, 'device_name' => $device])->assertOk();
        $register($tablet, 'tablet');
        $register($phone, 'phone');
        $active = fn () => DeviceToken::query()->where('is_active', true)->orderBy('device_id')->pluck('device_id')->all();
        $this->assertSame(['phone', 'tablet'], $active(), 'several devices per account');

        // Signing in again on the same device replaces its session instead of adding one.
        $tablet = $this->loginStore($this->manager, 'tablet');
        $sessions = $this->api($tablet)->getJson('/api/v1/store/sessions')->assertOk()->json('data.sessions');
        $this->assertCount(2, $sessions);
        $this->assertSame([true], array_values(array_filter(array_column($sessions, 'is_current'))));
        $other = collect($sessions)->firstWhere('is_current', false)['id'];

        $stranger = $this->account($this->store, 'employee');
        $this->app($stranger)->deleteJson("/api/v1/store/sessions/{$other}")->assertStatus(404)->assertJsonPath('error_code', 'session_not_found');
        $this->api($tablet)->deleteJson("/api/v1/store/sessions/{$other}")->assertOk();
        $this->api($phone)->getJson('/api/v1/store/me')->assertStatus(401);
        $this->assertSame(['tablet'], $active());

        $this->api($tablet)->postJson('/api/v1/store/logout')->assertOk();
        $this->api($tablet)->getJson('/api/v1/store/me')->assertStatus(401);
        $this->assertSame([], $active());
    }

    public function test_changing_the_password_and_an_admin_reset_end_the_other_sessions(): void
    {
        $here = $this->loginStore($this->manager, 'here');
        $there = $this->loginStore($this->manager, 'there');
        $this->api($here)->postJson('/api/v1/store/password', ['current_password' => self::PASSWORD, 'password' => 'Another-password-9', 'password_confirmation' => 'Another-password-9'])->assertOk();
        $this->api($here)->getJson('/api/v1/store/me')->assertOk();
        $this->api($there)->getJson('/api/v1/store/me')->assertStatus(401);

        app(StoreAccountService::class)->resetPassword($this->manager->fresh(), $this->admin);
        $this->api($here)->getJson('/api/v1/store/me')->assertStatus(401);
        $this->login($this->manager->username, 'Another-password-9')->assertStatus(401);
        $this->assertTrue($this->manager->fresh()->must_change_password);
    }

    public function test_sign_in_is_rate_limited_per_user_and_per_address(): void
    {
        foreach (range(1, 5) as $i) {
            $this->login($this->manager->username, 'wrong-password')->assertStatus(401);
        }
        $this->login($this->manager->username, self::PASSWORD)->assertStatus(429);
        // Another employee at the same counter is not locked out by it …
        $this->login($this->account($this->store, 'employee')->username, self::PASSWORD)->assertOk();
        // … but one address cannot try many usernames.
        $refused = collect(range(1, 20))->map(fn ($i) => $this->login('guess-'.$i, 'x')->status())->contains(429);
        $this->assertTrue($refused);
        $this->travel(61)->seconds();
        $this->login($this->manager->username, self::PASSWORD)->assertOk();
    }

    public function test_profile_changes_only_language_and_optional_alerts(): void
    {
        $token = $this->loginStore($this->manager);
        $before = $this->manager->fresh()->only(['name', 'username', 'role', 'store_id', 'permissions', 'all_branches']);
        $this->api($token)->patchJson('/api/v1/store/profile', ['language' => 'ar', 'muted_notifications' => ['collected'], 'role' => 'manager', 'name' => 'Changed', 'store_id' => 999, 'permissions' => ['*'], 'all_branches' => true])
            ->assertOk()->assertJsonPath('data.account.language', 'ar')->assertJsonPath('data.account.notifications.muted', ['collected']);
        $this->assertSame($before, $this->manager->fresh()->only(array_keys($before)));
        $this->api($token)->patchJson('/api/v1/store/profile', ['muted_notifications' => ['new_order']])->assertStatus(400);
        $this->api($token)->patchJson('/api/v1/store/profile', ['language' => 'fr'])->assertStatus(400);
        $this->assertSame(['collected'], $this->manager->fresh()->notification_preferences['muted']);

        $this->flushHeaders()->getJson('/api/v1/store/support')->assertOk()->assertJsonStructure(['data' => ['support_phone', 'support_whatsapp', 'support_email', 'support_phones']]);
        $this->flushHeaders()->getJson('/api/v1/store/app-version?platform=android&version=1.0.0')->assertOk();
    }

    public function test_there_is_no_registration_and_no_password_recovery_route(): void
    {
        $uris = collect(app('router')->getRoutes())->map(fn ($r) => $r->uri())->filter(fn ($uri) => str_starts_with($uri, 'api/v1/store/'));
        $this->assertGreaterThan(25, $uris->count());
        $this->assertSame([], $uris->filter(fn ($uri) => preg_match('/register|forgot|reset|credential|pdf|otp/', $uri))->values()->all());
        $this->assertSame(1, StoreAccount::query()->count());
    }
}
