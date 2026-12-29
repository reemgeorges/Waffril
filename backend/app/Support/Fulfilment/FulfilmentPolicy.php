<?php

namespace App\Support\Fulfilment;

use App\Exceptions\BusinessRuleException;
use App\Models\Branch;
use App\Support\Settings\PlatformSettings;

/**
 * WAFFRLI (2026-12-26, phase 6) — order preparation settings.
 *
 * SNAPSHOT keys are copied to `order_fulfilments.policy` when an order is
 * approved, so a settings change never moves the deadlines of an order in
 * progress. Everything else (default/min/max duration, who may extend, when
 * a reason is needed, readiness before pickup, smart dispatch on/off) is
 * read when the action happens.
 */
final class FulfilmentPolicy
{
    public const SNAPSHOT = [
        'confirmation_deadline_minutes', 'confirmation_reminder_minutes', 'unassigned_alert_minutes', 'arrival_buffer_minutes',
        'driver_late_minutes', 'driver_waiting_minutes', 'ready_waiting_minutes', 'pickup_reminder_minutes', 'pickup_uncollected_minutes',
    ];

    /** Quick choices offered to the store and the administrators. */
    public const QUICK_MINUTES = [5, 10, 15, 20, 30, 45, 60];

    public const QUICK_EXTENSIONS = [5, 10, 15];

    /** @return array<string, int> */
    public static function current(): array
    {
        return array_combine(self::SNAPSHOT, array_map(fn (string $key) => (int) PlatformSettings::get('fulfilment.'.$key), self::SNAPSHOT));
    }

    public static function min(): int
    {
        return (int) PlatformSettings::get('fulfilment.min_preparation_minutes');
    }

    public static function max(): int
    {
        return (int) PlatformSettings::get('fulfilment.max_preparation_minutes');
    }

    /** Branch → store → platform, kept inside the platform limits. */
    public static function defaultMinutes(?Branch $branch): int
    {
        $minutes = $branch?->default_preparation_minutes ?? $branch?->store?->default_preparation_minutes
            ?? PlatformSettings::get('fulfilment.default_preparation_minutes');

        return max(self::min(), min(self::max(), (int) $minutes));
    }

    /** @return list<int> the quick choices inside the platform limits */
    public static function quickMinutes(): array
    {
        return array_values(array_filter(self::QUICK_MINUTES, fn (int $m) => $m >= self::min() && $m <= self::max()));
    }

    public static function assertMinutes(?int $minutes): int
    {
        if ($minutes === null) {
            throw new BusinessRuleException(__('fulfilment.errors.preparation_required'), 422, errorCode: 'preparation_required');
        }
        if ($minutes < self::min() || $minutes > self::max()) {
            throw new BusinessRuleException(__('fulfilment.errors.preparation_out_of_range', ['min' => self::min(), 'max' => self::max()]), 422, errorCode: 'preparation_out_of_range');
        }

        return $minutes;
    }
}
