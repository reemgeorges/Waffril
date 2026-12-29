<?php

namespace App\Services\Push;

use App\Exceptions\BusinessRuleException;
use App\Models\DeviceToken;
use App\Models\Driver;
use App\Models\StoreAccount;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * WAFFRLI (2026-11-03) — FCM device tokens of customers and drivers.
 *
 * - A token identifies an app installation, so it belongs to whoever is
 *   signed in on it NOW: registering a token another account held moves it
 *   (the previous owner stops receiving pushes on that device).
 * - Customers: one active device (same rule as their sessions): registering
 *   deactivates every other token of the account.
 * - Drivers: at most waffrli.push.max_driver_devices active tokens; the
 *   least recently seen are deactivated.
 * - A token belongs to the session that registered it: when that session
 *   ends in any way, no push goes to it (DeviceToken::scopeDeliverable).
 * - Update / remove only the caller's own rows (others are 404).
 * - Token values are never logged or returned in full.
 */
class DeviceTokenService
{
    public function register(Model $owner, array $data): DeviceToken
    {
        return DB::transaction(function () use ($owner, $data) {
            $existing = DeviceToken::query()->where('token', $data['token'])->lockForUpdate()->first();
            if ($existing && ($existing->tokenable_type !== $owner->getMorphClass() || (int) $existing->tokenable_id !== (int) $owner->getKey())) {
                Log::info('push.token_moved', ['token_id' => $existing->id, 'from' => $existing->tokenable_type.':'.$existing->tokenable_id, 'to' => $owner->getMorphClass().':'.$owner->getKey()]);
            }

            $token = $existing ?? new DeviceToken(['token' => $data['token']]);
            $token->forceFill([
                'tokenable_type' => $owner->getMorphClass(),
                'tokenable_id' => $owner->getKey(),
                'platform' => $data['platform'],
                'device_id' => $data['device_id'] ?? null,
                'access_token_id' => self::sessionId($owner),
                'device_name' => $data['device_name'] ?? null,
                'is_active' => true,
                'revoked_at' => null,
                'last_seen_at' => now(),
            ])->save();

            // One live token per physical device (notification audit,
            // 2026-11-13): a refreshed FCM token from the same device_id
            // retires the old one, so the phone is not pushed twice and the
            // stale row does not use up the driver's device limit.
            if (filled($data['device_id'] ?? null)) {
                $this->ownedBy($owner)->where('device_id', $data['device_id'])->where('is_active', true)
                    ->whereKeyNot($token->id)->update(['is_active' => false, 'revoked_at' => now()]);
            }

            $this->enforceDeviceLimit($owner, $token);

            return $token->fresh();
        });
    }

    public function update(Model $owner, int|string $id, array $data): DeviceToken
    {
        return DB::transaction(function () use ($owner, $id, $data) {
            $token = $this->own($owner, $id, lock: true);
            if (isset($data['token']) && $data['token'] !== $token->token) {
                // The new value may still be attached to an older row (re-install): it is replaced.
                DeviceToken::query()->where('token', $data['token'])->whereKeyNot($token->id)->delete();
                $token->token = $data['token'];
            }
            $token->forceFill(array_filter([
                'platform' => $data['platform'] ?? null,
                'device_name' => $data['device_name'] ?? null,
            ], fn ($v) => $v !== null) + ['access_token_id' => self::sessionId($owner), 'is_active' => true, 'revoked_at' => null, 'last_seen_at' => now()])->save();

            $this->enforceDeviceLimit($owner, $token);

            return $token->fresh();
        });
    }

    public function remove(Model $owner, int|string $id): void
    {
        $this->own($owner, $id)->delete();
    }

    /** @return Collection<int, DeviceToken> */
    public function list(Model $owner): Collection
    {
        return $this->ownedBy($owner)->orderByDesc('is_active')->orderByDesc('last_seen_at')->get();
    }

    /** @return Collection<int, DeviceToken> active tokens a push may go to */
    public function activeFor(Model $owner): Collection
    {
        return $this->ownedBy($owner)->deliverable($owner->getMorphClass())->get();
    }

    /** The session making this request: the push token lives as long as it does. */
    public static function sessionId(Model $owner): ?int
    {
        $session = method_exists($owner, 'currentAccessToken') ? $owner->currentAccessToken() : null;

        return $session instanceof PersonalAccessToken ? (int) $session->getKey() : null;
    }

    /** A new session on the same device takes over the device's push token (the old session ends with it). */
    public function moveToSession(Model $owner, string $deviceId, int $sessionId): void
    {
        $this->ownedBy($owner)->where('device_id', $deviceId)->where('is_active', true)->update(['access_token_id' => $sessionId]);
    }

    /**
     * Sign-out of the current session: switches off the device's tokens, or all of the account's when the app
     * sends no device_id. A sign-out that arrives late (it was made offline) never touches a token that a
     * newer session of the same account has registered since.
     */
    public function signOut(Model $owner, ?int $sessionId, ?string $deviceId): void
    {
        $this->ownedBy($owner)->where('is_active', true)
            ->when(filled($deviceId), fn ($q) => $q->where('device_id', $deviceId)
                ->when($sessionId !== null, fn ($q) => $q->where(fn ($q) => $q->whereNull('access_token_id')->orWhere('access_token_id', '<=', $sessionId))))
            ->update(['is_active' => false, 'revoked_at' => now()]);
    }

    /** The account's other sessions ended (password change): their phones get no push. */
    public function keepOnlySession(Model $owner, int $sessionId): void
    {
        $active = fn () => $this->ownedBy($owner)->where('is_active', true);
        // A token without a known session may be this very phone: it is switched off only when this phone's own token is known.
        $known = $active()->where('access_token_id', $sessionId)->exists();
        $active()->where(fn ($q) => $q->where('access_token_id', '!=', $sessionId)->when($known, fn ($q) => $q->orWhereNull('access_token_id')))
            ->update(['is_active' => false, 'revoked_at' => now()]);
    }

    /** One device per account (driver sessions): its push token follows the new session, every other device's is switched off. */
    public function keepOnlyDevice(Model $owner, string $deviceId, int $sessionId): void
    {
        $this->ownedBy($owner)->where('is_active', true)->where(fn ($q) => $q->whereNull('device_id')->orWhere('device_id', '!=', $deviceId))
            ->where(fn ($q) => $q->whereNull('access_token_id')->orWhere('access_token_id', '!=', $sessionId))
            ->update(['is_active' => false, 'revoked_at' => now()]);
        $this->moveToSession($owner, $deviceId, $sessionId);
    }

    public function deactivateAll(Model $owner): void
    {
        $this->ownedBy($owner)->where('is_active', true)->update(['is_active' => false, 'revoked_at' => now()]);
    }

    public function deactivate(DeviceToken $token, string $reason): void
    {
        DeviceToken::query()->whereKey($token->id)->update([
            'is_active' => false,
            'revoked_at' => now(),
            'meta' => json_encode(array_merge((array) $token->meta, ['deactivated_reason' => $reason, 'deactivated_at' => now()->toIso8601String()])),
        ]);
    }

    protected function enforceDeviceLimit(Model $owner, DeviceToken $current): void
    {
        $others = $this->ownedBy($owner)->where('is_active', true)->whereKeyNot($current->id);
        if ($owner instanceof User) {
            $others->update(['is_active' => false, 'revoked_at' => now()]);

            return;
        }
        // 2026-12-26 (phase 6): a store account may be used on several tablets and phones.
        if ($owner instanceof Driver || $owner instanceof StoreAccount) {
            $keep = max(1, (int) config($owner instanceof Driver ? 'waffrli.push.max_driver_devices' : 'waffrli.push.max_store_devices', $owner instanceof Driver ? 3 : 10)) - 1;
            $stale = $others->orderByDesc('last_seen_at')->orderByDesc('id')->get()->slice($keep)->pluck('id');
            if ($stale->isNotEmpty()) {
                DeviceToken::query()->whereIn('id', $stale)->update(['is_active' => false, 'revoked_at' => now()]);
            }
        }
    }

    protected function own(Model $owner, int|string $id, bool $lock = false): DeviceToken
    {
        $token = ctype_digit((string) $id)
            ? $this->ownedBy($owner)->whereKey((int) $id)->when($lock, fn ($q) => $q->lockForUpdate())->first()
            : null;
        if (! $token) {
            throw new BusinessRuleException(__('messages.push.device_not_found'), 404);
        }

        return $token;
    }

    protected function ownedBy(Model $owner)
    {
        return DeviceToken::query()->where('tokenable_type', $owner->getMorphClass())->where('tokenable_id', $owner->getKey());
    }
}
