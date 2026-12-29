<?php

namespace App\Support\Settings;

use App\Models\Setting;

/**
 * WAFFRLI (2026-10-31) — registry of the platform settings the admin
 * panel edits and the services read. Values live in the `settings` table
 * (key/value JSON); `monetary` keys are in the default currency and are
 * flagged is_monetary so the future re-denomination job converts them.
 */
final class PlatformSettings
{
    /** @return array<string, array{group: string, type: string, default: mixed, monetary?: bool}> */
    public static function definitions(): array
    {
        return [
            'general.platform_name' => ['group' => 'general', 'type' => 'string', 'default' => 'WAFFRLI'],
            'support.phone' => ['group' => 'support', 'type' => 'phone', 'default' => null],
            'support.whatsapp' => ['group' => 'support', 'type' => 'phone', 'default' => null],
            // 2026-12-17: public company information (GET /api/v1/customer/auth/support).
            'support.email' => ['group' => 'support', 'type' => 'email', 'default' => null],
            // 2026-12-20: several support numbers, in display order:
            // [{phone, label: {ar, en}|null, whatsapp: bool, active: bool}].
            // support.phone / support.whatsapp stay as the legacy single fields.
            'support.phones' => ['group' => 'support', 'type' => 'phone_list', 'default' => [], 'max_items' => 20],
            'general.head_office_location' => ['group' => 'general', 'type' => 'string', 'default' => null],
            'general.commercial_registration_details' => ['group' => 'general', 'type' => 'text', 'default' => null],
            'operations.timezone' => ['group' => 'operations', 'type' => 'timezone', 'default' => 'Asia/Damascus'],
            'orders.accepting_new' => ['group' => 'maintenance', 'type' => 'bool', 'default' => true],
            // 2027-01-02: stops NEW self-pickup orders everywhere; each branch still has its own switch (off by default).
            'orders.pickup_enabled' => ['group' => 'maintenance', 'type' => 'bool', 'default' => true],
            // {ar, en}: shown to customers while new orders are paused.
            'maintenance.message' => ['group' => 'maintenance', 'type' => 'translated', 'default' => null],
            'orders.scheduled_acceptance_window_minutes' => ['group' => 'scheduled_orders', 'type' => 'int', 'default' => 60],
            'orders.scheduled_min_lead_minutes' => ['group' => 'scheduled_orders', 'type' => 'int', 'default' => 60],
            'orders.scheduled_max_days_ahead' => ['group' => 'scheduled_orders', 'type' => 'int', 'default' => 7],
            'delivery.driver_recommendation_limit' => ['group' => 'delivery', 'type' => 'int', 'default' => 5],
            // Delivery offers (dispatch B1, 2026-11-10). No effect until
            // config('dispatch.offers_enabled') is on; bounds in config/dispatch.php.
            // B4: optional min/max are enforced by the form and by PlatformSettingsService.
            'dispatch.offer_timeout_seconds' => ['group' => 'dispatch', 'type' => 'int', 'default' => 90, 'min' => 30, 'max' => 300],
            'dispatch.max_attempts_per_round' => ['group' => 'dispatch', 'type' => 'int', 'default' => 10, 'min' => 1, 'max' => 50],
            'dispatch.auto_recovery' => ['group' => 'dispatch', 'type' => 'bool', 'default' => true],
            // 2026-12-29: turn on once every driver has the app version that sends `installation_id` (DriverSessionService).
            'drivers.single_device_required' => ['group' => 'dispatch', 'type' => 'bool', 'default' => false],
            // B3: when a queued order may start a new automatic round.
            'dispatch.recovery_round_cooldown_minutes' => ['group' => 'dispatch', 'type' => 'int', 'default' => 5, 'min' => 1, 'max' => 1440],
            'dispatch.max_auto_rounds' => ['group' => 'dispatch', 'type' => 'int', 'default' => 2, 'min' => 0, 'max' => 10],
            // B4: driver ranking for automatic offers (fair rotation is the only strategy implemented).
            'dispatch.rotation_strategy' => ['group' => 'dispatch', 'type' => 'select', 'default' => 'fair_rotation', 'options' => ['fair_rotation']],
            'dispatch.location_fresh_minutes' => ['group' => 'dispatch', 'type' => 'int', 'default' => 10, 'min' => 1, 'max' => 120],
            // UX overhaul (2026-11-12): the category offered first when a
            // category is deleted and its stores/products need another one.
            'catalog.fallback_store_category_id' => ['group' => 'catalog', 'type' => 'store_category', 'default' => null],
            'catalog.fallback_product_category_id' => ['group' => 'catalog', 'type' => 'product_category', 'default' => null],
            // 2026-12-20 — driver trips. The office is the default departure and
            // return point (map picker in the settings page).
            'office.name' => ['group' => 'office', 'type' => 'string', 'default' => null],
            'office.address' => ['group' => 'office', 'type' => 'text', 'default' => null],
            'office.lat' => ['group' => 'office', 'type' => 'latitude', 'default' => null],
            'office.lng' => ['group' => 'office', 'type' => 'longitude', 'default' => null],
            // Within this distance of the office a GPS fix counts as "at the office".
            'office.arrival_radius_m' => ['group' => 'office', 'type' => 'int', 'default' => 300, 'min' => 50, 'max' => 5000],
            // optional: after the last delivery the driver chooses; required: the trip ends only at the office.
            'office.return_policy' => ['group' => 'office', 'type' => 'select', 'default' => 'optional', 'options' => ['optional', 'required']],
            // A trip left open with no order (e.g. an older driver app that never ends it) is closed
            // automatically after this many idle minutes; a later order then starts a new trip.
            'office.trip_auto_close_minutes' => ['group' => 'office', 'type' => 'int', 'default' => 120, 'min' => 15, 'max' => 1440],
            // 2026-12-23: after "Return to office" the trip completes by itself after this many
            // minutes (arrival confirmation is optional; the locked return distance is kept).
            'office.return_auto_complete_minutes' => ['group' => 'office', 'type' => 'int', 'default' => 90, 'min' => 15, 'max' => 1440],
            // Driver pay (in the driver pay currency, stored units). Nothing is
            // computed until an admin enables it; no rate is hard-coded.
            'office.driver_rate_per_km' => ['group' => 'office', 'type' => 'money', 'default' => null],
            'driver_pay.enabled' => ['group' => 'driver_pay', 'type' => 'bool', 'default' => false],
            'driver_pay.base_per_trip' => ['group' => 'driver_pay', 'type' => 'money', 'default' => null],
            'driver_pay.per_delivery' => ['group' => 'driver_pay', 'type' => 'money', 'default' => null],
            'driver_pay.minimum_per_trip' => ['group' => 'driver_pay', 'type' => 'money', 'default' => null],
            'driver_pay.pay_return_distance' => ['group' => 'driver_pay', 'type' => 'bool', 'default' => false],
            'driver_pay.allow_estimated_distance' => ['group' => 'driver_pay', 'type' => 'bool', 'default' => false],
            // 2026-12-26 (phase 6) — store application and order preparation. Deadlines and alert
            // thresholds are SNAPSHOTTED on each order when an admin approves it
            // (FulfilmentPolicy::SNAPSHOT); the other keys are read when an action is made.
            // Relations between them: PlatformSettingsService::validateFulfilment().
            'fulfilment.store_app_enabled' => ['group' => 'fulfilment', 'type' => 'bool', 'default' => true],
            'fulfilment.confirmation_deadline_minutes' => ['group' => 'fulfilment', 'type' => 'int', 'default' => 3, 'min' => 1, 'max' => 60],
            // After the request; 0 = no reminder.
            'fulfilment.confirmation_reminder_minutes' => ['group' => 'fulfilment', 'type' => 'int', 'default' => 2, 'min' => 0, 'max' => 59],
            'fulfilment.default_preparation_minutes' => ['group' => 'fulfilment', 'type' => 'int', 'default' => 20, 'min' => 1, 'max' => 600],
            'fulfilment.min_preparation_minutes' => ['group' => 'fulfilment', 'type' => 'int', 'default' => 1, 'min' => 1, 'max' => 600],
            'fulfilment.max_preparation_minutes' => ['group' => 'fulfilment', 'type' => 'int', 'default' => 180, 'min' => 1, 'max' => 600],
            'fulfilment.extension_policy' => ['group' => 'fulfilment', 'type' => 'select', 'default' => 'all', 'options' => ['all', 'managers', 'none']],
            // A single change of this many minutes or more needs a written reason…
            'fulfilment.extension_reason_minutes' => ['group' => 'fulfilment', 'type' => 'int', 'default' => 15, 'min' => 1, 'max' => 600],
            // …and so does every change from this one on (3 = the third).
            'fulfilment.extension_reason_from' => ['group' => 'fulfilment', 'type' => 'int', 'default' => 3, 'min' => 1, 'max' => 50],
            'fulfilment.pickup_requires_ready' => ['group' => 'fulfilment', 'type' => 'bool', 'default' => true],
            'fulfilment.pause_policy' => ['group' => 'fulfilment', 'type' => 'select', 'default' => 'managers', 'options' => ['all', 'managers', 'none']],
            'fulfilment.unassigned_alert_minutes' => ['group' => 'fulfilment_alerts', 'type' => 'int', 'default' => 10, 'min' => 1, 'max' => 120],
            'fulfilment.smart_dispatch' => ['group' => 'fulfilment_alerts', 'type' => 'bool', 'default' => true],
            'fulfilment.arrival_buffer_minutes' => ['group' => 'fulfilment_alerts', 'type' => 'int', 'default' => 3, 'min' => 0, 'max' => 60],
            'fulfilment.driver_late_minutes' => ['group' => 'fulfilment_alerts', 'type' => 'int', 'default' => 10, 'min' => 1, 'max' => 240],
            'fulfilment.driver_waiting_minutes' => ['group' => 'fulfilment_alerts', 'type' => 'int', 'default' => 10, 'min' => 1, 'max' => 240],
            // 2027-01-02: self-pickup, minutes after "ready". 0 = no reminder to the customer.
            'fulfilment.pickup_reminder_minutes' => ['group' => 'fulfilment_alerts', 'type' => 'int', 'default' => 0, 'min' => 0, 'max' => 240],
            'fulfilment.pickup_uncollected_minutes' => ['group' => 'fulfilment_alerts', 'type' => 'int', 'default' => 30, 'min' => 1, 'max' => 600],
            'fulfilment.ready_waiting_minutes' => ['group' => 'fulfilment_alerts', 'type' => 'int', 'default' => 15, 'min' => 1, 'max' => 240],
            'plus.renewal_request_lead_days' => ['group' => 'plus', 'type' => 'int', 'default' => 3],
            // PLUS benefits (2026-11-12). Applied to cycles confirmed from now on
            // (each cycle snapshots them); a member's approved free-delivery
            // override still wins over the global allowance.
            'plus.free_deliveries_limit' => ['group' => 'plus', 'type' => 'int', 'default' => 10, 'min' => 0, 'max' => 100],
            // % off the delivery fee once a cycle's free deliveries are used up.
            'plus.delivery_discount_percentage' => ['group' => 'plus', 'type' => 'int', 'default' => 50, 'min' => 0, 'max' => 100],
            // Subscribing = contacting the admins on WhatsApp (paid off-platform;
            // an admin activates the membership). E.164; null = action disabled.
            'plus.subscription_whatsapp' => ['group' => 'plus', 'type' => 'phone', 'default' => null],
            'plus.subscription_message' => ['group' => 'plus', 'type' => 'string', 'default' => 'مرحبا ارغب في الاشتراك في وفرلي بلس'],
        ];
    }

    /**
     * Container key of the per-request memo (2026-11-21, capacity audit):
     * get() ran one query per call, e.g. 12 identical queries for a list of
     * 12 branches. The memo is a SCOPED instance: a new one for every HTTP
     * request, and Laravel resets it before every queue job, so long-running
     * workers never keep a stale value. Saving or deleting a Setting clears it.
     */
    public const MEMO = 'waffrli.platform_settings.memo';

    /** @return \ArrayObject<string, mixed> */
    private static function memo(): \ArrayObject
    {
        if (! app()->bound(self::MEMO)) {
            app()->scoped(self::MEMO, fn () => new \ArrayObject);
        }

        return app(self::MEMO);
    }

    /** Forget the values read in this request/job (called when a Setting is saved or deleted). */
    public static function forgetMemo(): void
    {
        if (app()->resolved(self::MEMO)) {
            app(self::MEMO)->exchangeArray([]);
        }
    }

    public static function get(string $key): mixed
    {
        $memo = self::memo();
        if ($memo->offsetExists($key)) {
            return $memo[$key];
        }

        return $memo[$key] = self::read($key);
    }

    private static function read(string $key): mixed
    {
        $definition = self::definitions()[$key] ?? null;
        // Raw stored JSON (toBase): the model's `json` cast would decode it a second time.
        $value = Setting::query()->where('key', $key)->toBase()->value('value');

        if ($value === null) {
            return $definition['default'] ?? null;
        }

        return match ($definition['type'] ?? 'string') {
            'int' => (int) json_decode((string) $value, true),
            'bool' => (bool) json_decode((string) $value, true),
            'translated' => self::translations(json_decode((string) $value, true)),
            'phone_list' => array_values(array_filter((array) json_decode((string) $value, true), 'is_array')),
            'latitude', 'longitude' => is_numeric($decoded = json_decode((string) $value, true)) ? (float) $decoded : null,
            'money' => is_numeric($decoded = json_decode((string) $value, true)) ? (string) $decoded : null,
            default => json_decode((string) $value, true),
        };
    }

    /**
     * The public support contacts shown before sign-in in the store and driver apps: the settings the
     * administrators publish for support, nothing else. Null when not set.
     *
     * @return array{support_phone: ?string, support_whatsapp: ?string, support_email: ?string, support_phones: list<array<string, mixed>>}
     */
    public static function supportContacts(): array
    {
        $phones = self::supportPhones();
        $email = self::get('support.email');

        return [
            'support_phone' => self::get('support.phone') ?: ($phones[0]['phone'] ?? null),
            'support_whatsapp' => self::get('support.whatsapp') ?: (collect($phones)->firstWhere('is_whatsapp', true)['phone'] ?? null),
            'support_email' => filled($email) ? $email : null,
            'support_phones' => $phones,
        ];
    }

    /**
     * 2026-12-20 — the ACTIVE support numbers in admin order, localized label.
     *
     * @return list<array{phone: string, label: ?string, is_whatsapp: bool, whatsapp_url: ?string}>
     */
    public static function supportPhones(?string $locale = null): array
    {
        $locale ??= app()->getLocale();
        $rows = [];
        foreach ((array) self::get('support.phones') as $entry) {
            if (! is_array($entry) || ! ($entry['active'] ?? true) || ! is_string($entry['phone'] ?? null) || ! preg_match('/^\+[1-9]\d{6,14}$/', $entry['phone'])) {
                continue;
            }
            $labels = is_array($entry['label'] ?? null) ? $entry['label'] : [];
            $label = $labels[$locale] ?? null;
            foreach (['ar', 'en'] as $fallback) {
                $label = filled($label) ? $label : ($labels[$fallback] ?? null);
            }
            $whatsapp = (bool) ($entry['whatsapp'] ?? false);
            $rows[] = [
                'phone' => $entry['phone'],
                'label' => filled($label) ? (string) $label : null,
                'is_whatsapp' => $whatsapp,
                'whatsapp_url' => $whatsapp ? 'https://wa.me/'.ltrim($entry['phone'], '+') : null,
            ];
        }

        return $rows;
    }

    /**
     * A translated setting in the requested (or current) locale, falling back
     * to the other supported language; null when neither is set.
     */
    public static function text(string $key, ?string $locale = null): ?string
    {
        $values = (array) self::get($key);
        $locale ??= app()->getLocale();
        foreach (array_unique([$locale, config('app.fallback_locale', 'en'), 'ar', 'en']) as $candidate) {
            if (filled($values[$candidate] ?? null)) {
                return $values[$candidate];
            }
        }

        return null;
    }

    /**
     * {ar, en} from a stored value. A legacy plain string is assigned to ONE
     * language by its script (Arabic letters → ar, otherwise en); the other
     * language stays empty rather than being invented.
     *
     * @return array{ar: ?string, en: ?string}
     */
    public static function translations(mixed $value): array
    {
        if (is_string($value)) {
            $value = preg_match('/\p{Arabic}/u', $value) ? ['ar' => $value] : ['en' => $value];
        }

        return ['ar' => ($value['ar'] ?? null) ?: null, 'en' => ($value['en'] ?? null) ?: null];
    }

    public static function timezone(): string
    {
        $tz = self::get('operations.timezone');

        return is_string($tz) && in_array($tz, timezone_identifiers_list(), true) ? $tz : config('app.timezone', 'UTC');
    }
}
