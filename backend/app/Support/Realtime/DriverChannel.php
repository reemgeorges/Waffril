<?php

namespace App\Support\Realtime;

use App\Models\Driver;
use App\Models\DriverSession;
use App\Models\PersonalAccessToken;
use App\Services\Driver\DriverSessionService;

/**
 * WAFFRLI (2026-12-29) — the private channel a driver's events go to NOW.
 *
 * Deleting a token does not close a WebSocket that is already open, so a
 * device-bound session has a channel of its own (`driver.{id}.{key}`). When
 * another device takes over, events move to the new session's channel at once
 * and the old device's subscription stays silent. A driver without a bound
 * session (older app versions) keeps `driver.{id}`.
 *
 * Read when the event is sent (queue worker), never when it is created.
 */
final class DriverChannel
{
    public static function name(int $driverId): string
    {
        // A session whose token is gone (deactivation, password reset) receives nothing more.
        $key = DriverSession::query()->where('active_driver_id', $driverId)
            ->whereIn('access_token_id', PersonalAccessToken::query()->select('id'))->value('channel_key');

        return self::of($driverId, $key);
    }

    public static function of(int $driverId, ?string $key): string
    {
        return 'driver.'.$driverId.($key !== null ? '.'.$key : '');
    }

    /** May this request's token listen on `driver.{id}` ($key null) or `driver.{id}.{key}`? Only its own session's channel. */
    public static function allows(Driver $driver, ?string $key): bool
    {
        $active = DriverSession::query()->where('active_driver_id', $driver->id)->first();
        if ($active === null) {
            return $key === null && ! DriverSessionService::required();
        }

        return $key !== null && hash_equals((string) $active->channel_key, $key)
            && (int) $driver->currentAccessToken()?->getKey() === (int) $active->access_token_id;
    }

    /** A device-bound session gets its order events on its own channel, so it never needs the customer's `order.{id}`. */
    public static function isBound(Driver $driver): bool
    {
        return DriverSession::query()->where('active_driver_id', $driver->id)->exists();
    }
}
