<?php

/**
 * WAFFRLI (2026-11-01) — seeding configuration.
 *
 * The essential seeders never invent business data: the default currency
 * and every extra currency (with its exchange rate) are created only when
 * they are explicitly configured here. Rates are "units per 1 default
 * unit" and are entered by an operator, never fetched or guessed.
 *
 *   WAFFRLI_DEFAULT_CURRENCY=USD
 *   WAFFRLI_EXTRA_CURRENCIES="SYP:13000:0,EUR:0.92:2"   (code:rate:decimals)
 */
return [
    'seed' => [
        'default_currency' => env('WAFFRLI_DEFAULT_CURRENCY'),
        'extra_currencies' => env('WAFFRLI_EXTRA_CURRENCIES'),
    ],

    /** Known display metadata for configured currency codes. */
    'currency_catalogue' => [
        'USD' => ['name' => ['en' => 'US Dollar', 'ar' => 'دولار أمريكي'], 'symbol' => '$', 'decimals' => 2],
        'SYP' => ['name' => ['en' => 'Syrian Pound', 'ar' => 'ليرة سورية'], 'symbol' => 'ل.س', 'decimals' => 0],
        'EUR' => ['name' => ['en' => 'Euro', 'ar' => 'يورو'], 'symbol' => '€', 'decimals' => 2],
        'TRY' => ['name' => ['en' => 'Turkish Lira', 'ar' => 'ليرة تركية'], 'symbol' => '₺', 'decimals' => 2],
    ],

    /*
     * 2026-12-29: the store categories (slugs) that count as restaurants for GET /api/v1/customer/packages;
     * sweets, bakeries and cafés are included (owner decision).
     * A category made in the dashboard gets its slug from its English name ("Restaurants" → restaurants);
     * hama-* come from the Hama catalog. Comma-separated in the environment to change the list.
     */
    'restaurant_category_slugs' => array_values(array_filter(array_map('trim', explode(',', (string) env(
        'WAFFRLI_RESTAURANT_CATEGORY_SLUGS',
        'restaurants,hama-restaurants,hama-grills,hama-pizza-fast-food,hama-sweets-bakeries,hama-cafes-juices,demo-restaurants,demo-bakeries'
    ))))),

    'driver_map' => [
        // A stored position older than this is shown as stale on the map.
        'stale_after_minutes' => (int) env('WAFFRLI_DRIVER_LOCATION_STALE_MINUTES', 10),
        'refresh_seconds' => (int) env('WAFFRLI_DRIVER_MAP_REFRESH_SECONDS', 30),
        // OpenStreetMap standard tiles. Their usage policy requires the
        // attribution below and forbids heavy use: for production traffic
        // configure your own tile server or a commercial provider here.
        'tile_url' => env('WAFFRLI_MAP_TILE_URL', 'https://tile.openstreetmap.org/{z}/{x}/{y}.png'),
        'tile_attribution' => env('WAFFRLI_MAP_TILE_ATTRIBUTION', '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a> contributors'),
        // Drivers with any stored position are listed when "active only" is off;
        // more than this many are not drawn (the filters narrow the list).
        'max_drivers' => (int) env('WAFFRLI_DRIVER_MAP_MAX_DRIVERS', 500),
    ],

    /*
     * Road routes on the admin operations map (2026-12-16), requested by the
     * SERVER (App\Services\Maps\RoutePlanner), never by the browser.
     * driver: none (default: approximate straight lines, no ETA) | osrm
     * (an OSRM-compatible /route/v1 service: self-hosted OSRM, or a hosted
     * OSRM API; put any key in the URL here, it is never sent to browsers).
     * The public demo router.project-osrm.org is NOT for production use.
     */
    // 2026-12-23: dashboard image uploads are converted to WebP (App\Services\Media\ImageOptimizer).
    'images' => [
        'quality' => (int) env('WAFFRLI_IMAGE_WEBP_QUALITY', 82),
        // Refuse images whose header declares more pixels than this (decompression bombs).
        'max_pixels' => (int) env('WAFFRLI_IMAGE_MAX_PIXELS', 40000000),
    ],

    'routing' => [
        'driver' => env('WAFFRLI_ROUTING_DRIVER', 'none'),
        'osrm_url' => env('WAFFRLI_ROUTING_OSRM_URL'),
        'profile' => env('WAFFRLI_ROUTING_PROFILE', 'driving'),
        'timeout_seconds' => (int) env('WAFFRLI_ROUTING_TIMEOUT', 4),
        'cache_seconds' => (int) env('WAFFRLI_ROUTING_CACHE_SECONDS', 900),
        // Origin rounding for the cache (4 ≈ 11 m: precise enough to navigate from).
        'origin_precision' => (int) env('WAFFRLI_ROUTING_ORIGIN_PRECISION', 4),
        // The map asks for a new route only when the driver is this far off the drawn one.
        'deviation_meters' => (int) env('WAFFRLI_ROUTING_DEVIATION_METERS', 150),
        // Driver navigation (GET /api/v1/driver/orders/{order}/route): a GPS fix is
        // used only when at most this old and at least this accurate.
        'max_fix_age_seconds' => (int) env('WAFFRLI_ROUTING_MAX_FIX_AGE', 30),
        'max_accuracy_meters' => (int) env('WAFFRLI_ROUTING_MAX_ACCURACY', 50),
        'driver_requests_per_minute' => (int) env('WAFFRLI_ROUTING_DRIVER_PER_MINUTE', 20),
    ],

    /*
     * Customer identity (2026-11-03). Phone OTP only for customers.
     */
    'customer' => [
        // National numbers starting with 0 (e.g. 0912 345 678) are normalized with this country code.
        'default_country_code' => env('WAFFRLI_DEFAULT_COUNTRY_CODE', '963'),
        // Country rules for the NATIONAL part of a phone (after the country
        // code). Countries not listed only need a valid E.164 shape. Syria:
        // mobile numbers are 9 + 8 digits (e.g. +963 938 764 750); WhatsApp
        // and SMS codes go to mobiles only.
        'phone_rules' => [
            '963' => '/^9\d{8}$/',
        ],
        'otp_channel' => 'sms',
        // When SMS delivery fails, retry once over WhatsApp.
        'whatsapp_fallback' => (bool) env('WAFFRLI_OTP_WHATSAPP_FALLBACK', true),
        'registration_token_ttl_minutes' => 15,
        /*
         * Phase 6 (2026-12-24): automatic removal of the personal data of closed accounts after the
         * recovery window (waffrli:anonymize-closed-accounts, daily). OFF until the project owner approves
         * the retention policy: docs/waffrli/personal-data-cleanup.md. The preview works while it is off.
         */
        'personal_data_cleanup' => [
            'enabled' => (bool) env('WAFFRLI_PERSONAL_DATA_CLEANUP_ENABLED', false),
            // Extra days to wait after the 30-day recovery window has ended.
            'delay_days' => (int) env('WAFFRLI_PERSONAL_DATA_CLEANUP_DELAY_DAYS', 0),
            // Accounts per run.
            'batch' => (int) env('WAFFRLI_PERSONAL_DATA_CLEANUP_BATCH', 50),
            // Kept unless the owner decides otherwise.
            'erase_rating_comments' => (bool) env('WAFFRLI_PERSONAL_DATA_ERASE_RATING_COMMENTS', false),
            'erase_delivery_photos' => (bool) env('WAFFRLI_PERSONAL_DATA_ERASE_DELIVERY_PHOTOS', false),
        ],
        // The legacy email/password /api/v1/user/* customer flow is replaced
        // by phone OTP (/api/v1/customer/*). It stays loadable only when this
        // is explicitly enabled (the legacy starter-kit test-suite does).
        'legacy_password_auth' => (bool) env('WAFFRLI_LEGACY_USER_AUTH', false),
    ],

    /*
    | Interactive API docs (Scalar) at /docs, built from
    | docs/waffrli/openapi/waffrli-api.yaml (php artisan waffrli:openapi).
    | Opt-in for local/shared development; never registered in production.
    */
    'api_docs' => [
        'enabled' => (bool) env('WAFFRLI_API_DOCS_ENABLED', false),
    ],

    /*
     * Text-message transport for OTPs. `fake` (default) never sends anything
     * and is refused in production; `twilio` and `lightotp` need real
     * credentials in the environment. Credentials are never committed.
     */
    'messaging' => [
        'driver' => env('WAFFRLI_SMS_DRIVER', 'fake'),
        // LightOTP (2026-12-05): WhatsApp OTP delivery. Delivery only; Laravel
        // generates and verifies the code. The key lives ONLY in the server
        // environment (.env.production), never in Git or the mobile apps.
        'lightotp' => [
            'base_url' => env('LIGHTOTP_BASE_URL', 'https://api.lightotp.com'),
            'api_key' => env('LIGHTOTP_API_KEY'),
            // ar | en | auto (= the request's locale, falling back to ar)
            'language' => env('LIGHTOTP_LANGUAGE', 'ar'),
            // Accept-Language: language of LightOTP ERROR messages only. Keep
            // "en" so the documented errorMessage codes are matched exactly.
            'error_language' => env('LIGHTOTP_ERROR_LANGUAGE', 'en'),
            'connect_timeout' => (int) env('LIGHTOTP_CONNECT_TIMEOUT', 5),
            'timeout' => (int) env('LIGHTOTP_TIMEOUT', 8),
            // Retries for timeouts/5xx only, with the SAME idempotency key (0-3).
            'retries' => (int) env('LIGHTOTP_RETRIES', 1),
            'retry_delay_ms' => 300,
        ],
        'twilio' => [
            'account_sid' => env('TWILIO_ACCOUNT_SID'),
            'auth_token' => env('TWILIO_AUTH_TOKEN'),
            'sms_from' => env('TWILIO_SMS_FROM'),
            'whatsapp_from' => env('TWILIO_WHATSAPP_FROM'),
            'timeout' => 10,
        ],
    ],

    /*
     * Development-only helpers. The OTP peek endpoint exists ONLY when the
     * environment is local/testing, the fake transport is active AND this
     * token is set; it is never registered in production.
     */
    /*
    | Push notifications (FCM HTTP v1). Credentials ONLY from the environment:
    | either FIREBASE_CREDENTIALS (path to a service-account JSON kept outside
    | the repository) or FIREBASE_PROJECT_ID + FIREBASE_CLIENT_EMAIL +
    | FIREBASE_PRIVATE_KEY. Driver `fake` records messages in memory (refused
    | in production); nothing is pushed while `enabled` is false.
    */
    // 2026-11-17: admin panel display timezone when the browser's zone is not
    // known yet (first request, cookies blocked). Empty: the operations
    // timezone setting, else UTC. Storage always stays UTC.
    'admin_display_timezone' => env('WAFFRLI_ADMIN_DISPLAY_TIMEZONE'),

    // 2026-11-16 (Phase 9): grouped error store (Monitoring → Errors).
    'monitoring' => [
        'errors_enabled' => (bool) env('WAFFRLI_ERROR_MONITOR_ENABLED', true),
        // Days to keep resolved/ignored groups, and any group not seen since.
        'resolved_retention_days' => (int) env('WAFFRLI_ERROR_RETENTION_DAYS', 30),
        'stale_retention_days' => (int) env('WAFFRLI_ERROR_STALE_RETENTION_DAYS', 90),
    ],

    /*
    | App sessions nobody uses any more (e.g. signed out offline and never opened again).
    | "Unused" = no API request at all; every request renews the session. The owner approved
    | the periods on 2026-12-25: docs/waffrli/stale-sessions.md. Ending sessions stays OFF until it is switched on.
    */
    'sessions' => [
        // Reversible: no push to a session unused for push_idle_days. It stays signed in, and
        // opening the app is enough to receive again.
        'push_pause_enabled' => (bool) env('WAFFRLI_PUSH_PAUSE_ENABLED', true),
        'push_idle_days' => [
            'customer' => (int) env('WAFFRLI_PUSH_IDLE_DAYS_CUSTOMER', 60),
            'driver' => (int) env('WAFFRLI_PUSH_IDLE_DAYS_DRIVER', 30),
            'store' => (int) env('WAFFRLI_PUSH_IDLE_DAYS_STORE', 30),
        ],
        // Not reversible: the session is deleted and the person signs in again.
        'cleanup_enabled' => (bool) env('WAFFRLI_SESSION_CLEANUP_ENABLED', false),
        'idle_days' => [
            'customer' => (int) env('WAFFRLI_SESSION_IDLE_DAYS_CUSTOMER', 180),
            'driver' => (int) env('WAFFRLI_SESSION_IDLE_DAYS_DRIVER', 90),
            'store' => (int) env('WAFFRLI_SESSION_IDLE_DAYS_STORE', 90),
        ],
        // Push tokens that were switched off are deleted after this many days (same switch).
        'push_token_retention_days' => (int) env('WAFFRLI_PUSH_TOKEN_RETENTION_DAYS', 90),
        // Sessions ended per kind of account and run.
        'batch' => (int) env('WAFFRLI_SESSION_CLEANUP_BATCH', 1000),
    ],

    'push' => [
        'enabled' => (bool) env('WAFFRLI_PUSH_ENABLED', false),
        'driver' => env('WAFFRLI_PUSH_DRIVER', 'fake'),
        'queue' => env('WAFFRLI_PUSH_QUEUE', 'default'),
        'tries' => 3,
        // Skip the push when the recipient's private Reverb channel is occupied
        // (the app is open and already received the broadcast).
        'skip_when_online' => (bool) env('WAFFRLI_PUSH_SKIP_WHEN_ONLINE', true),
        'max_driver_devices' => 3,
        // 2026-12-26 (phase 6): devices per store account (kitchen tablets, managers' phones).
        'max_store_devices' => 10,
        'fcm' => [
            'credentials' => env('FIREBASE_CREDENTIALS'),
            'project_id' => env('FIREBASE_PROJECT_ID'),
            'client_email' => env('FIREBASE_CLIENT_EMAIL'),
            'private_key' => env('FIREBASE_PRIVATE_KEY'),
            'timeout' => 10,
        ],
        'marketing_chunk' => 500,
    ],

    /*
    | Default-currency switch (CurrencyRedenominationService). OFF unless
    | explicitly enabled after the MySQL concurrency/integrity tests pass on
    | the target database (tests/Feature/Currency).
    */
    'currency' => [
        'redenomination_enabled' => (bool) env('WAFFRLI_CURRENCY_SWITCH_ENABLED', false),
        'operational_default' => env('WAFFRLI_OPERATIONAL_CURRENCY', 'SYP'),
        'customer_currencies' => array_values(array_filter(array_map('trim', explode(',', (string) env('WAFFRLI_CUSTOMER_CURRENCIES', 'SYP'))))),
        // The operational rate an operator has explicitly approved, in the
        // DISPLAYED denomination (new SYP per 1 accounting-base unit; the
        // stored 13000 old SYP equals 130 new). Admin amounts are typed in
        // the operational currency only while the stored rate equals it;
        // empty = not approved (admins keep typing base amounts). A changed
        // stored rate revokes the approval. See OperationalMoney.
        'approved_operational_rate' => env('WAFFRLI_APPROVED_OPERATIONAL_RATE'),
        // Denominations (2026-11-15, App\Support\Money\Denomination). The
        // owner adopted the NEW Syrian pound: 100 old SYP = 1 new SYP (a
        // fixed legal ratio, not an exchange rate). The SYP row and every
        // stored SYP amount are in OLD pounds (rate 13000 per USD, 0
        // decimals); people see and type NEW pounds with 2 decimals (qirsh).
        // If the stored data is ever redenominated, set stored to "new" so
        // the factor becomes 1 and nothing is converted twice.
        'denominations' => [
            'SYP' => [
                'stored' => env('WAFFRLI_SYP_STORED_DENOMINATION', 'old'),
                'display' => env('WAFFRLI_SYP_DISPLAY_DENOMINATION', 'new'),
                'units' => ['old' => 1, 'new' => 100],
                'decimals' => ['old' => 0, 'new' => 2],
            ],
        ],
        // Arabic display symbols for codes whose stored symbol is Latin.
        'arabic_symbols' => ['SYP' => 'ل.س'],
    ],

    /*
     * 2026-12-07 — ADMIN-ASSISTED customer OTP (Filament page "OTP assistance").
     * OFF unless WAFFRLI_ASSISTED_OTP_ENABLED=true. An operator with the
     * dedicated permission `customers.assist_otp` (not part of any role
     * template) may issue ONE single-use login/registration code after
     * independently verifying the phone owner (docs/security/assisted-otp.md).
     * The code is shown once to the operator, stored hashed, expires quickly
     * and is never logged.
     */
    'assisted_otp' => [
        'enabled' => (bool) env('WAFFRLI_ASSISTED_OTP_ENABLED', false),
        'ttl_minutes' => 5,
        'reauth_minutes' => 5,
        'per_admin_per_hour' => 10,
        'per_phone_per_hour' => 3,
        // Ways the operator proved the phone's owner is the person asking.
        // A caller merely claiming a number is NOT a method.
        'verification_methods' => ['outbound_call_to_number', 'in_person', 'verified_video_call', 'verified_registered_contact'],
    ],
];
