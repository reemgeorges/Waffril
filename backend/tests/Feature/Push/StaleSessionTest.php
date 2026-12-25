<?php

namespace Tests\Feature\Push;

use App\Models\DeviceToken;
use App\Models\Driver;
use App\Models\PersonalAccessToken;
use App\Notifications\Channels\PushChannel;
use App\Services\Auth\StaleSessionCleaner;
use App\Services\Driver\DriverAdminService;
use App\Services\Push\DeviceTokenService;
use App\Services\Push\FakePushTransport;
use App\Services\StoreApp\StoreAccountService;
use App\Support\Auth\SessionPolicy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Tests\Feature\StoreApp\StoreAppTestCase;

/**
 * WAFFRLI (stale sessions) — a phone signed out offline that never comes
 * back: its session and its notifications end after a configured time,
 * without touching any session that is still used.
 */
class StaleSessionTest extends StoreAppTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['waffrli.push.enabled' => true, 'waffrli.push.skip_when_online' => false]);
        FakePushTransport::reset();
    }

    /** @return array{0: string, 1: string} the session's bearer token and the phone's push token */
    private function phone(Model $account, string $kind, string $device): array
    {
        $bearer = $account->createToken($device, ['customer' => ['user', '*'], 'driver' => ['driver', '*'], 'store' => ['store']][$kind])->plainTextToken;
        $push = 'fcm-test-token-'.str_repeat('x', 20).'-'.$device;
        $this->api($bearer)->postJson("/api/v1/{$kind}/device-tokens", ['token' => $push, 'platform' => 'android', 'device_id' => $device, 'device_name' => 'Phone'])->assertOk();

        return [$bearer, $push];
    }

    private function touchSession(string $bearer, int $daysAgo): void
    {
        DB::table('personal_access_tokens')->where('id', (int) $bearer)->update(['last_used_at' => now()->subDays($daysAgo)]);
    }

    private function reaches(Model $account, string $push): bool
    {
        FakePushTransport::reset();
        $account->fresh()->notifyNow(new class extends Notification
        {
            public function via(object $n): array
            {
                return [PushChannel::class];
            }

            public function toPush(object $n): array
            {
                return ['title' => 'Test', 'body' => 'Test', 'data' => ['event' => 'test']];
            }
        });

        return FakePushTransport::to($push) !== [];
    }

    private function accounts(): array
    {
        return ['customer' => $this->customer(), 'driver' => $this->driver($this->city), 'store' => $this->manager];
    }

    private function clean(array $options = []): void
    {
        $this->artisan('waffrli:cleanup-stale-sessions', $options)->assertSuccessful();
    }

    public function test_sessions_stay_until_the_cleanup_is_switched_on(): void
    {
        $this->assertFalse(SessionPolicy::cleanupEnabled());
        foreach ($this->accounts() as $kind => $account) {
            [$bearer, $push] = $this->phone($account, $kind, 'old-'.$kind);
            $this->touchSession($bearer, 900);
            $this->assertTrue($this->reaches($account, $push), 'The push pause is off in this test.');
        }
        $before = [DB::table('personal_access_tokens')->get(), DB::table('device_tokens')->get()];
        $this->clean();
        $this->clean(['--dry-run' => true]);
        config(['waffrli.sessions.cleanup_enabled' => true]);
        $this->clean(['--dry-run' => true]);
        $this->assertEquals($before, [DB::table('personal_access_tokens')->get(), DB::table('device_tokens')->get()]);
    }

    public function test_an_abandoned_session_ends_with_its_notifications_and_every_used_one_stays(): void
    {
        config(['waffrli.sessions.cleanup_enabled' => true]);
        foreach ($this->accounts() as $kind => $account) {
            $days = (int) config("waffrli.sessions.idle_days.{$kind}");
            [$lost, $lostPush] = $this->phone($account, $kind, 'lost-'.$kind);
            // A second phone of a driver or store. (A customer has one phone: another customer stands in.)
            $other = $kind === 'customer' ? $this->customer() : $account;
            [$used, $usedPush] = $this->phone($other, $kind, 'used-'.$kind);
            $this->touchSession($lost, $days + 1);
            $this->touchSession($used, $days - 1);

            $this->clean();

            $this->assertNull(PersonalAccessToken::find((int) $lost), $kind);
            $this->assertFalse($this->reaches($account, $lostPush), $kind);
            $this->assertTrue($this->reaches($other, $usedPush), $kind);

            $this->api($lost)->getJson("/api/v1/{$kind}/me")->assertUnauthorized();
            $this->api($used)->getJson("/api/v1/{$kind}/me")->assertOk();
        }
    }

    public function test_a_phone_that_comes_back_during_the_run_keeps_its_session(): void
    {
        config(['waffrli.sessions.cleanup_enabled' => true]);
        $driver = $this->driver($this->city);
        [$bearer, $push] = $this->phone($driver, 'driver', 'back');
        $this->touchSession($bearer, 400);
        // Between the run's list of sessions and its DELETE, the phone makes a request.
        $done = false;
        DB::listen(function ($query) use (&$done, $bearer) {
            if (! $done && preg_match('/^select .id., .tokenable_id. from .personal_access_tokens./', $query->sql)) {
                $done = true;
                $this->touchSession($bearer, 0);
            }
        });

        $counts = app(StaleSessionCleaner::class)->run('driver', false, 100);

        $this->assertTrue($done);
        $this->assertSame(0, $counts['sessions']);
        $this->assertTrue($this->reaches($driver, $push));
        $this->api($bearer)->getJson('/api/v1/driver/me')->assertOk();
    }

    public function test_the_push_pause_silences_an_unused_phone_and_opening_the_app_is_enough_to_resume(): void
    {
        config(['waffrli.sessions.push_pause_enabled' => true]);
        foreach ($this->accounts() as $kind => $account) {
            $days = (int) config("waffrli.sessions.push_idle_days.{$kind}");
            [$bearer, $push] = $this->phone($account, $kind, 'quiet-'.$kind);
            $this->touchSession($bearer, $days - 1);
            $this->assertTrue($this->reaches($account, $push), $kind);
            $this->touchSession($bearer, $days + 1);
            $this->assertFalse($this->reaches($account, $push), $kind);

            $this->api($bearer)->getJson("/api/v1/{$kind}/notifications")->assertOk();
            $this->assertTrue($this->reaches($account, $push), $kind.': no new sign-in and no new registration needed');
        }
    }

    public function test_by_default_the_pause_is_on_and_ending_sessions_is_off(): void
    {
        // The suite pins the pause off (phpunit.xml), so the shipped default is read from the file.
        $source = (string) file_get_contents(config_path('waffrli.php'));
        $this->assertStringContainsString("env('WAFFRLI_PUSH_PAUSE_ENABLED', true)", $source);
        $this->assertStringContainsString("env('WAFFRLI_SESSION_CLEANUP_ENABLED', false)", $source);
        $this->assertSame(['customer' => 60, 'driver' => 30, 'store' => 30], config('waffrli.sessions.push_idle_days'));
        $this->assertSame(['customer' => 180, 'driver' => 90, 'store' => 90], config('waffrli.sessions.idle_days'));
    }

    public function test_a_late_offline_sign_out_never_touches_the_newer_session(): void
    {
        $driver = $this->driver($this->city);
        [$old] = $this->phone($driver, 'driver', 'same-phone');
        // Signed out offline, then the same driver signs in again on the same phone.
        [$new, $push] = $this->phone($driver, 'driver', 'same-phone');

        $this->api($old)->postJson('/api/v1/driver/logout', ['device_id' => 'same-phone'])->assertOk();
        $this->api($old)->postJson('/api/v1/driver/logout', ['device_id' => 'same-phone'])->assertUnauthorized();

        $this->assertTrue($this->reaches($driver, $push));
        $this->api($new)->getJson('/api/v1/driver/me')->assertOk();
        $this->api($new)->postJson('/api/v1/driver/logout', ['device_id' => 'same-phone'])->assertOk();
        $this->assertFalse($this->reaches($driver, $push));
    }

    public function test_a_session_ended_in_any_way_gets_no_push_at_once(): void
    {
        // Password change: the driver's other phones.
        $driver = $this->driver($this->city);
        $driver->forceFill(['password' => 'old-password-123'])->save();
        [$mine, $minePush] = $this->phone($driver, 'driver', 'mine');
        [, $otherPush] = $this->phone($driver, 'driver', 'other');
        $this->api($mine)->postJson('/api/v1/driver/password', ['current_password' => 'old-password-123', 'password' => 'new-password-123', 'password_confirmation' => 'new-password-123'])->assertOk();
        $this->assertTrue($this->reaches($driver, $minePush));
        $this->assertFalse($this->reaches($driver, $otherPush));
        $this->assertSame(1, DeviceToken::query()->where('tokenable_id', $driver->id)->where('is_active', true)->count());

        // Account switched off by an administrator.
        app(DriverAdminService::class)->setActive($driver->fresh(), false, $this->admin);
        $this->assertFalse($this->reaches($driver, $minePush));

        // One store session ended by an administrator; the other tablet keeps working.
        [$first, $firstPush] = $this->phone($this->manager, 'store', 'tablet-1');
        [, $secondPush] = $this->phone($this->manager, 'store', 'tablet-2');
        app(StoreAccountService::class)->revokeSessions($this->manager, $this->admin, (int) $first);
        $this->assertFalse($this->reaches($this->manager, $firstPush));
        $this->assertTrue($this->reaches($this->manager, $secondPush));
    }

    public function test_tokens_registered_before_the_link_follow_the_account(): void
    {
        config(['waffrli.sessions.cleanup_enabled' => true]);
        [$gone, $here] = [$this->driver($this->city), $this->driver($this->city)];
        foreach ([$gone, $here] as $i => $driver) {
            [$bearer, $pushes[]] = $this->phone($driver, 'driver', 'legacy-'.$i);
            $this->touchSession($bearer, $i === 0 ? 200 : 1);
        }
        DeviceToken::query()->update(['access_token_id' => null]);
        $this->assertTrue($this->reaches($gone, $pushes[0]), 'Unknown session: unchanged until the cleanup is on.');

        $this->clean();

        $this->assertFalse($this->reaches($gone, $pushes[0]));
        $this->assertTrue($this->reaches($here, $pushes[1]));
    }

    public function test_accounts_with_the_same_id_are_never_mixed_and_admins_are_never_touched(): void
    {
        config(['waffrli.sessions.cleanup_enabled' => true]);
        $driver = $this->driver($this->city);
        $user = $this->customer();
        if (Driver::query()->find($user->id) === null) {
            DB::table('drivers')->where('id', $driver->id)->update(['id' => $user->id]);
        }
        $twin = Driver::query()->findOrFail($user->id);
        [$customerBearer, $customerPush] = $this->phone($user, 'customer', 'c');
        [$driverBearer, $driverPush] = $this->phone($twin, 'driver', 'd');
        $this->touchSession($driverBearer, 120); // over the driver limit, under the customer one
        $this->touchSession($customerBearer, 120);
        $adminToken = (int) $this->admin->createToken('admin')->plainTextToken;
        DB::table('personal_access_tokens')->where('id', $adminToken)->update(['last_used_at' => now()->subYears(3)]);

        $this->clean();

        $this->assertFalse($this->reaches($twin, $driverPush));
        $this->assertTrue($this->reaches($user, $customerPush));
        $this->assertNotNull(PersonalAccessToken::find($adminToken));

        // A link to another account's session is worthless.
        DeviceToken::query()->where('token', $customerPush)->update(['access_token_id' => $adminToken]);
        $this->assertTrue(app(DeviceTokenService::class)->activeFor($user)->isEmpty());
    }

    public function test_old_switched_off_tokens_are_deleted_and_a_wrong_setting_cannot_sign_everyone_out(): void
    {
        config(['waffrli.sessions.cleanup_enabled' => true, 'waffrli.sessions.idle_days.driver' => 0, 'waffrli.sessions.push_idle_days.driver' => 0, 'waffrli.sessions.push_pause_enabled' => true]);
        $driver = $this->driver($this->city);
        [$bearer, $push] = $this->phone($driver, 'driver', 'now');
        $this->touchSession($bearer, 5);
        foreach (['recent' => 10, 'old' => 100] as $name => $days) {
            DeviceToken::query()->create(['tokenable_type' => $driver->getMorphClass(), 'tokenable_id' => $driver->id, 'token' => 'off-'.$name, 'is_active' => false, 'revoked_at' => now()->subDays($days)]);
        }

        $this->clean();

        $this->assertTrue($this->reaches($driver, $push));
        $this->assertSame(['off-recent'], DeviceToken::query()->where('is_active', false)->pluck('token')->all());
    }

    public function test_signing_in_again_on_the_same_device_keeps_its_notifications(): void
    {
        $bearer = $this->loginStore($this->manager, 'kitchen');
        $push = 'fcm-test-token-'.str_repeat('x', 20).'-kitchen';
        $this->api($bearer)->postJson('/api/v1/store/device-tokens', ['token' => $push, 'platform' => 'android', 'device_id' => 'kitchen'])->assertOk();
        $this->app['auth']->forgetGuards();
        $again = $this->loginStore($this->manager, 'kitchen');

        $this->api($bearer)->getJson('/api/v1/store/me')->assertUnauthorized();
        $this->api($again)->getJson('/api/v1/store/me')->assertOk();
        $this->assertTrue($this->reaches($this->manager, $push));
    }
}
