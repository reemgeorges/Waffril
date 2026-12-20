<?php

namespace App\Support\Trips;

use App\Models\Currency;
use App\Services\Currency\OperationalMoney;
use App\Support\Settings\PlatformSettings;

/**
 * WAFFRLI (2026-12-20) — the driver pay policy and the office, read from
 * Platform Settings. Amounts are exact decimal strings in STORED units of
 * the pay currency (the operational currency, else the default one).
 * Nothing is paid until an admin enables driver pay; no rate is invented.
 */
final class DriverPayPolicy
{
    public static function currency(): ?Currency
    {
        return OperationalMoney::currency() ?? Currency::query()->default()->first();
    }

    /** @return array{name: ?string, address: ?string, lat: float, lng: float, arrival_radius_m: int}|null */
    public static function office(): ?array
    {
        $lat = PlatformSettings::get('office.lat');
        $lng = PlatformSettings::get('office.lng');
        if (! is_numeric($lat) || ! is_numeric($lng) || ((float) $lat === 0.0 && (float) $lng === 0.0)) {
            return null;
        }

        return [
            'name' => PlatformSettings::get('office.name'),
            'address' => PlatformSettings::get('office.address'),
            'lat' => (float) $lat,
            'lng' => (float) $lng,
            'arrival_radius_m' => (int) PlatformSettings::get('office.arrival_radius_m'),
        ];
    }

    public static function returnRequired(): bool
    {
        return PlatformSettings::get('office.return_policy') === 'required';
    }

    public static function enabled(): bool
    {
        return (bool) PlatformSettings::get('driver_pay.enabled') && self::currency() !== null;
    }

    /** The policy snapshot stored on a finalized trip. */
    public static function snapshot(): array
    {
        $currency = self::currency();

        return [
            'enabled' => self::enabled(),
            'currency_id' => $currency?->id,
            'currency_code' => $currency?->code,
            'per_km' => PlatformSettings::get('office.driver_rate_per_km'),
            'base_per_trip' => PlatformSettings::get('driver_pay.base_per_trip'),
            'per_delivery' => PlatformSettings::get('driver_pay.per_delivery'),
            'minimum_per_trip' => PlatformSettings::get('driver_pay.minimum_per_trip'),
            'pay_return_distance' => (bool) PlatformSettings::get('driver_pay.pay_return_distance'),
            'allow_estimated_distance' => (bool) PlatformSettings::get('driver_pay.allow_estimated_distance'),
            'return_policy' => PlatformSettings::get('office.return_policy'),
            'captured_at' => now()->toIso8601String(),
        ];
    }
}
