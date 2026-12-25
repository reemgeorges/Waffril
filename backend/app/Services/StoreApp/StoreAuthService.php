<?php

namespace App\Services\StoreApp;

use App\Exceptions\BusinessRuleException;
use App\Models\DeviceToken;
use App\Models\PersonalAccessToken;
use App\Models\StoreAccount;
use App\Services\Push\DeviceTokenService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

/**
 * WAFFRLI (2026-12-26, phase 6) — self-service of a store account: sign in
 * with username and password, sessions, password. There is no registration
 * and no password recovery by the employee: administrators provision and
 * reset (StoreAccountService).
 *
 * Tokens carry the abilities ["store", "device:<id>"], never "*". The device
 * ability links a session to the FCM token of the same device, so signing a
 * session out also silences that device.
 */
class StoreAuthService
{
    public function __construct(protected StoreAppAccess $access) {}

    /** @return array{token: string, account: StoreAccount} */
    public function login(string $username, string $password, ?string $deviceName, ?string $deviceId): array
    {
        $account = StoreAccount::query()->where('username', mb_strtolower(trim($username)))->first();

        // One answer for an unknown username and a wrong password; the hash is checked either way.
        if ($account === null || ! Hash::check($password, $account->password ?? self::dummyHash())) {
            if ($account === null) {
                Hash::check($password, self::dummyHash());
            }
            Log::notice('store_app.login_failed', ['account_id' => $account?->id]);
            throw new BusinessRuleException(__('fulfilment.errors.login_failed'), 401, errorCode: 'login_failed');
        }
        $this->assertUsable($account);

        $abilities = ['store'];
        if (filled($deviceId)) {
            $abilities[] = 'device:'.$deviceId;
            // Signing in again on the same device replaces its previous session.
            $this->sessionsOf($account)->filter(fn (PersonalAccessToken $t) => self::deviceOf($t) === $deviceId)->each->delete();
        }
        $session = $account->createToken(mb_substr($deviceName ?: 'store-app', 0, 100), $abilities);
        if (filled($deviceId)) {
            app(DeviceTokenService::class)->moveToSession($account, $deviceId, (int) $session->accessToken->getKey());
        }
        $token = $session->plainTextToken;
        $account->forceFill(['last_login_at' => now(), 'last_activity_at' => now()])->save();

        return ['token' => $token, 'account' => $account];
    }

    /** The one rule for "may this account use the application now" (sign-in and every request). */
    public function assertUsable(StoreAccount $account): void
    {
        [$code, $message] = match (true) {
            ! $account->is_active || $account->trashed() => ['account_inactive', 'account_inactive'],
            $account->suspended_at !== null => ['account_suspended', 'account_suspended'],
            ! $this->access->storeEnabled($account) => ['store_app_disabled', 'store_disabled'],
            default => [null, null],
        };
        if ($code !== null) {
            throw new BusinessRuleException(__('fulfilment.errors.'.$message), 403, errorCode: $code);
        }
    }

    public function logout(StoreAccount $account): void
    {
        $token = $account->currentAccessToken();
        if ($token instanceof PersonalAccessToken) {
            $this->end($account, $token);
        }
    }

    /** First sign-in and later changes. Every other session ends. */
    public function changePassword(StoreAccount $account, string $current, string $new): void
    {
        if (! Hash::check($current, $account->password)) {
            throw new BusinessRuleException(__('fulfilment.errors.password_current_wrong'), 422, errorCode: 'current_password_wrong');
        }
        DB::transaction(function () use ($account, $new) {
            $account->forceFill(['password' => $new, 'must_change_password' => false, 'password_changed_at' => now()])->save();
            $this->endOthers($account);
        });
        Log::info('store_app.password_changed', ['account_id' => $account->id]);
    }

    /** @return Collection<int, PersonalAccessToken> */
    public function sessionsOf(StoreAccount $account): Collection
    {
        return $account->tokens()->orderByDesc('last_used_at')->orderByDesc('id')->get();
    }

    /** @return list<array<string, mixed>> */
    public function sessions(StoreAccount $account): array
    {
        $current = $account->currentAccessToken()?->getKey();

        return $this->sessionsOf($account)->map(fn (PersonalAccessToken $t) => [
            'id' => (int) $t->id, 'device_name' => $t->name, 'is_current' => $t->id === $current,
            'signed_in_at' => $t->created_at?->toIso8601String(), 'last_used_at' => $t->last_used_at?->toIso8601String(),
        ])->values()->all();
    }

    public function endSession(StoreAccount $account, int $id): void
    {
        $token = $account->tokens()->whereKey($id)->first();
        if ($token === null) {
            throw new BusinessRuleException(__('fulfilment.errors.session_not_found'), 404, errorCode: 'session_not_found');
        }
        $this->end($account, $token);
    }

    public function endOthers(StoreAccount $account): int
    {
        $current = $account->currentAccessToken()?->getKey();
        $others = $this->sessionsOf($account)->reject(fn (PersonalAccessToken $t) => $t->id === $current);
        $others->each(fn (PersonalAccessToken $t) => $this->end($account, $t));

        return $others->count();
    }

    private function end(StoreAccount $account, PersonalAccessToken $token): void
    {
        $device = self::deviceOf($token);
        DeviceToken::query()->where('tokenable_type', $account->getMorphClass())->where('tokenable_id', $account->id)->where('is_active', true)
            // A session without a device id cannot be matched to one device: stop all, the others register again.
            ->when($device !== null, fn ($q) => $q->where('device_id', $device))
            ->update(['is_active' => false, 'revoked_at' => now()]);
        $token->delete();
    }

    private static function deviceOf(PersonalAccessToken $token): ?string
    {
        foreach ((array) $token->abilities as $ability) {
            if (str_starts_with((string) $ability, 'device:')) {
                return substr((string) $ability, 7);
            }
        }

        return null;
    }

    private static function dummyHash(): string
    {
        static $hash;

        return $hash ??= Hash::make('waffrli-timing-only');
    }
}
