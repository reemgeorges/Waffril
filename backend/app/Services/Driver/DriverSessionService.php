<?php

namespace App\Services\Driver;

use App\Events\Realtime\DriverSessionReplaced;
use App\Exceptions\BusinessRuleException;
use App\Models\DeviceToken;
use App\Models\Driver;
use App\Models\DriverSession;
use App\Models\DriverSessionTakeover;
use App\Models\PersonalAccessToken;
use App\Services\Push\DeviceTokenService;
use App\Services\Realtime\Realtime;
use App\Support\Realtime\DriverChannel;
use App\Support\Settings\PlatformSettings;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * WAFFRLI (2026-12-29) — one signed-in device per driver.
 *
 * - The app sends `installation_id`, a random id it creates once per
 *   installation. Signing in again on the same installation renews the session.
 * - Another device holding a session: nothing is revoked. The answer is 409
 *   `driver_active_session_exists` with a single-use takeover token, valid for
 *   TAKEOVER_MINUTES and only for this driver, this installation and exactly
 *   the sessions the driver was asked about.
 * - Confirming ends those sessions (token, push, live channel) and starts the
 *   new one in one transaction. Only the session moves: orders, trips, GPS
 *   history, payments and settlements belong to the driver and are not touched.
 * - Every path locks the driver row first, so simultaneous sign-ins are
 *   decided one after the other; a unique index backs it up.
 * - Rollout: an app without `installation_id` signs in as before, but can
 *   neither replace nor join a device-bound session. Once every driver has the
 *   new version, `drivers.single_device_required` makes the id mandatory.
 */
class DriverSessionService
{
    public const TAKEOVER_MINUTES = 3;

    /** Ended sessions are remembered this long, to tell the old device why it was signed out. */
    private const REMEMBER_DAYS = 90;

    public static function required(): bool
    {
        return (bool) PlatformSettings::get('drivers.single_device_required');
    }

    /**
     * Sign-in after the password was checked.
     *
     * @return array{token: string, driver: Driver, session: array<string, mixed>}
     */
    public function start(Driver $driver, ?string $installationId, ?string $deviceName): array
    {
        return $this->decide(fn () => $this->startLocked($this->lock($driver), $installationId, $deviceName));
    }

    /** @return array{token: string, driver: Driver, session: array<string, mixed>} */
    public function takeOver(string $takeoverToken, string $installationId, ?string $deviceName): array
    {
        $hash = hash('sha256', $takeoverToken);
        $driverId = DriverSessionTakeover::query()->where('challenge_hash', $hash)->value('driver_id');
        $driver = $driverId ? Driver::query()->find($driverId) : null;
        if ($driver === null) {
            throw $this->invalidTakeover();
        }

        return $this->decide(function () use ($driver, $hash, $installationId, $deviceName) {
            $driver = $this->lock($driver);
            // Read again under the lock and removed at once: whatever happens next, it cannot be used twice.
            $challenge = DriverSessionTakeover::query()->where('challenge_hash', $hash)->first();
            $challenge?->delete();
            if ($challenge === null || $challenge->expires_at->isPast()
                || ! hash_equals($challenge->installation_hash, self::installationHash($installationId))
                || ! hash_equals($challenge->credential_hash, self::credentialHash($driver))) {
                return $this->invalidTakeover();
            }
            $others = $this->others($driver, $challenge->installation_hash);
            // A session that started after the question was asked is not what the driver agreed to end.
            if ($others->pluck('id')->diff($challenge->access_token_ids)->isNotEmpty()) {
                return $this->invalidTakeover();
            }

            return $this->open($driver, $installationId, $deviceName);
        });
    }

    /**
     * An app that was updated while signed in links its existing session to
     * the installation, without asking for the password again.
     *
     * @return array<string, mixed>
     */
    public function bind(Driver $driver, string $installationId, ?string $deviceName): array
    {
        $tokenId = DeviceTokenService::sessionId($driver);

        return $this->decide(function () use ($driver, $tokenId, $installationId, $deviceName) {
            $driver = $this->lock($driver);
            $token = $driver->tokens()->whereKey($tokenId)->first();
            if (! $token instanceof PersonalAccessToken) {
                return new BusinessRuleException(__('messages.unauthenticated'), 401);
            }
            $this->endGone($driver);
            $active = $this->active($driver);
            $hash = self::installationHash($installationId);
            if ($active !== null && (int) $active->access_token_id === (int) $token->id) {
                return hash_equals((string) $active->installation_hash, $hash) ? self::describe($active)
                    : new BusinessRuleException(__('messages.driver.session.other_installation'), 409, errorCode: 'driver_session_installation_mismatch');
            }
            $others = $this->others($driver, $hash)->where('id', '!=', $token->id);
            if ($others->isNotEmpty()) {
                return $this->conflict($driver, $hash, $others->push($token));
            }
            $this->endTokens($driver, $this->live($driver)->where('id', '!=', $token->id), DriverSession::ENDED_RENEWED);

            return self::describe($this->remember($driver, $token, $hash, $deviceName, $installationId));
        });
    }

    /** What the app needs to know about the session of this request. */
    public function describeCurrent(Driver $driver): array
    {
        $active = $this->active($driver);

        return self::describe($active !== null && (int) $active->access_token_id === DeviceTokenService::sessionId($driver) ? $active : null, $driver);
    }

    public function signedOut(Driver $driver, ?int $accessTokenId): void
    {
        DriverSession::query()->where('active_driver_id', $driver->id)->where('access_token_id', $accessTokenId)
            ->update(['active_driver_id' => null, 'ended_at' => now(), 'end_reason' => DriverSession::ENDED_SIGNED_OUT]);
    }

    /** True when this (no longer valid) bearer token was replaced by a sign-in on another device. */
    public static function wasReplaced(?string $bearer): bool
    {
        if ($bearer === null || ! str_contains($bearer, '|')) {
            return false;
        }

        return DriverSession::query()->where('token_hash', hash('sha256', explode('|', $bearer, 2)[1]))
            ->where('end_reason', DriverSession::ENDED_REPLACED)->exists();
    }

    /** In "required" mode a session that is not linked to an installation is not accepted any more. */
    public static function needsBinding(Driver $driver): bool
    {
        return self::required() && ! DriverSession::query()->where('active_driver_id', $driver->id)
            ->where('access_token_id', DeviceTokenService::sessionId($driver))->exists();
    }

    /** A refusal is returned, not thrown, inside the transaction: what it wrote (the question, or its removal) must be kept. */
    private function decide(\Closure $work): array
    {
        $result = DB::transaction($work, 3);
        if ($result instanceof BusinessRuleException) {
            throw $result;
        }

        return $result;
    }

    private function startLocked(Driver $driver, ?string $installationId, ?string $deviceName): array|BusinessRuleException
    {
        $this->endGone($driver);
        if ($installationId === null) {
            if (self::required()) {
                return new BusinessRuleException(__('messages.driver.session.update_required'), 403, errorCode: 'driver_app_update_required');
            }
            if ($this->active($driver) !== null) {
                return new BusinessRuleException(__('messages.driver.session.active_elsewhere_old_app'), 409, errorCode: 'driver_active_session_exists', current: ['takeover' => null]);
            }

            return $this->issue($driver, $deviceName)[0] + ['session' => self::describe(null, $driver)];
        }
        $hash = self::installationHash($installationId);
        $others = $this->others($driver, $hash);

        return $others->isNotEmpty() ? $this->conflict($driver, $hash, $others) : $this->open($driver, $installationId, $deviceName);
    }

    /** Ends every session of the driver and starts the new one. */
    private function open(Driver $driver, string $installationId, ?string $deviceName): array
    {
        $hash = self::installationHash($installationId);
        $others = $this->others($driver, $hash);
        $channels = $others->isEmpty() ? [] : [DriverChannel::name((int) $driver->id)];
        $this->endTokens($driver, $others, DriverSession::ENDED_REPLACED);
        $this->endTokens($driver, $this->live($driver), DriverSession::ENDED_RENEWED);
        DriverSessionTakeover::query()->where('driver_id', $driver->id)->delete();
        [$result, $token] = $this->issue($driver, $deviceName);
        $session = $this->remember($driver, $token, $hash, $deviceName, $installationId);
        if ($channels !== []) {
            Realtime::publish(new DriverSessionReplaced($channels));
            Log::info('driver.session_replaced', ['driver_id' => $driver->id, 'ended' => $others->count()]);
        }

        return $result + ['session' => self::describe($session)];
    }

    private function conflict(Driver $driver, string $installationHash, Collection $others): BusinessRuleException
    {
        $plain = Str::random(64);
        DriverSessionTakeover::query()->where('driver_id', $driver->id)
            ->where(fn ($q) => $q->where('installation_hash', $installationHash)->orWhere('expires_at', '<', now()))->delete();
        $challenge = DriverSessionTakeover::query()->create([
            'driver_id' => $driver->id, 'challenge_hash' => hash('sha256', $plain), 'installation_hash' => $installationHash,
            'credential_hash' => self::credentialHash($driver), 'access_token_ids' => $others->pluck('id')->values()->all(),
            'expires_at' => now()->addMinutes(self::TAKEOVER_MINUTES),
        ]);

        return new BusinessRuleException(__('messages.driver.session.active_elsewhere'), 409, errorCode: 'driver_active_session_exists', current: ['takeover' => [
            'token' => $plain, 'expires_at' => $challenge->expires_at->toIso8601String(), 'expires_in_seconds' => self::TAKEOVER_MINUTES * 60,
        ]]);
    }

    private function lock(Driver $driver): Driver
    {
        $driver = Driver::query()->lockForUpdate()->find($driver->getKey());
        if ($driver === null || ! $driver->is_active) {
            throw new BusinessRuleException(__('messages.driver.account_inactive'), 403, errorCode: 'account_inactive');
        }

        return $driver;
    }

    private function active(Driver $driver): ?DriverSession
    {
        return DriverSession::query()->where('active_driver_id', $driver->id)->first();
    }

    /** @return Collection<int, PersonalAccessToken> tokens the API still accepts */
    private function live(Driver $driver): Collection
    {
        $minutes = config('sanctum.expiration');

        return $driver->tokens()->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->when($minutes, fn ($q) => $q->where('created_at', '>', now()->subMinutes((int) $minutes)))->get()->toBase();
    }

    /**
     * Live sessions of other installations. A session from before this feature
     * counts as this device when its push token was registered with the same id.
     */
    private function others(Driver $driver, string $installationHash): Collection
    {
        $live = $this->live($driver);
        $known = DriverSession::query()->where('driver_id', $driver->id)->whereIn('access_token_id', $live->pluck('id'))->pluck('installation_hash', 'access_token_id');
        $pushDevices = DeviceToken::query()->where('tokenable_type', $driver->getMorphClass())->where('tokenable_id', $driver->id)
            ->whereIn('access_token_id', $live->pluck('id'))->whereNotNull('device_id')->get(['access_token_id', 'device_id'])
            ->mapWithKeys(fn (DeviceToken $d) => [(int) $d->access_token_id => self::installationHash($d->device_id)]);

        return $live->reject(fn ($t) => ($known[$t->id] ?? $pushDevices[$t->id] ?? null) === $installationHash)->values();
    }

    /** A session whose token no longer exists (deactivation, password reset, expiry) is closed before deciding. */
    private function endGone(Driver $driver): void
    {
        $active = $this->active($driver);
        if ($active !== null && ! $this->live($driver)->contains('id', $active->access_token_id)) {
            $active->update(['active_driver_id' => null, 'ended_at' => now(), 'end_reason' => DriverSession::ENDED_GONE]);
        }
        DriverSession::query()->where('driver_id', $driver->id)->where('ended_at', '<', now()->subDays(self::REMEMBER_DAYS))->delete();
    }

    /** @param  Collection<int, PersonalAccessToken>  $tokens */
    private function endTokens(Driver $driver, Collection $tokens, string $reason): void
    {
        foreach ($tokens as $token) {
            $session = DriverSession::query()->firstOrNew(['driver_id' => $driver->id, 'access_token_id' => $token->id], ['token_hash' => $token->token, 'device_name' => $token->name, 'started_at' => $token->created_at ?? now()]);
            $session->fill(['active_driver_id' => null, 'ended_at' => now(), 'end_reason' => $reason])->save();
            $token->delete();
        }
    }

    /** @return array{0: array{token: string, driver: Driver}, 1: PersonalAccessToken} */
    private function issue(Driver $driver, ?string $deviceName): array
    {
        $new = $driver->createToken(mb_substr($deviceName ?: 'driver-app', 0, 100), ['driver', '*']);

        return [['token' => $new->plainTextToken, 'driver' => $driver->fresh(['city'])], $new->accessToken];
    }

    private function remember(Driver $driver, PersonalAccessToken $token, string $hash, ?string $deviceName, string $installationId): DriverSession
    {
        $session = DriverSession::query()->create([
            'driver_id' => $driver->id, 'active_driver_id' => $driver->id, 'access_token_id' => $token->id, 'token_hash' => $token->token, 'installation_hash' => $hash,
            'channel_key' => Str::lower(Str::random(32)), 'device_name' => $deviceName !== null ? mb_substr($deviceName, 0, 100) : null, 'started_at' => now(),
        ]);
        app(DeviceTokenService::class)->keepOnlyDevice($driver, $installationId, (int) $token->id);

        return $session;
    }

    private static function describe(?DriverSession $session, ?Driver $driver = null): array
    {
        return [
            'device_bound' => $session !== null,
            'realtime_channel' => 'private-'.($session !== null ? DriverChannel::of((int) $session->driver_id, $session->channel_key) : DriverChannel::of((int) $driver?->id, null)),
        ];
    }

    private function invalidTakeover(): BusinessRuleException
    {
        return new BusinessRuleException(__('messages.driver.session.takeover_invalid'), 422, errorCode: 'driver_takeover_invalid');
    }

    private static function installationHash(string $installationId): string
    {
        return hash('sha256', $installationId);
    }

    /** Changes with the password, so a password reset cancels a pending question. */
    private static function credentialHash(Driver $driver): string
    {
        return hash('sha256', (string) $driver->password);
    }
}
