<?php

namespace App\Services\Driver;

use App\Exceptions\BusinessRuleException;
use App\Jobs\Delivery\RecoverDeliveryDispatch;
use App\Models\Driver;
use App\Services\Delivery\DeliveryOfferService;
use App\Services\Push\DeviceTokenService;
use App\Services\Realtime\Realtime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * WAFFRLI driver API (2026-11-02) — driver self-service: phone + password
 * login (accounts are created by admins in Filament; there is no
 * self-registration), logout, password change, the few profile fields a
 * driver may edit, and availability.
 *
 * Availability is consistent with assignments: a driver with an assigned
 * or picked-up delivery cannot go offline (that would strand the order);
 * only `available` and `offline` exist.
 */
class DriverAccountService
{
    public const EDITABLE_PROFILE_FIELDS = ['language'];

    public function __construct(protected DriverSessionService $sessions) {}

    /** @return array{token: string, driver: Driver, session: array<string, mixed>} */
    public function login(string $phone, string $password, ?string $deviceName, ?string $installationId = null): array
    {
        $driver = Driver::query()->where('phone', $phone)->first();

        // Same message for unknown phone and wrong password (no account enumeration);
        // Hash::check still runs against a dummy hash to keep timing similar.
        if (! $driver || ! Hash::check($password, $driver->password ?? Hash::make('dummy-password-for-timing'))) {
            throw new BusinessRuleException(__('messages.driver.invalid_credentials'), 401);
        }
        if (! $driver->is_active) {
            throw new BusinessRuleException(__('messages.driver.account_inactive'), 403, errorCode: 'account_inactive');
        }

        // 2026-12-29: one device per driver; another device's session is asked about, never dropped silently.
        return $this->sessions->start($driver, $installationId, $deviceName);
    }

    /**
     * Signs out this session and stops push to the device (notification
     * audit, 2026-11-13; same rule as customers): the device's tokens when
     * the app sends its device_id, otherwise all of this driver's tokens.
     */
    public function logout(Driver $driver, ?string $deviceId = null): void
    {
        $sessionId = DeviceTokenService::sessionId($driver);
        $driver->currentAccessToken()?->delete();
        $this->sessions->signedOut($driver, $sessionId);
        app(DeviceTokenService::class)->signOut($driver, $sessionId, $deviceId);
    }

    /** Changes the password and ends every OTHER session of this driver, including push to those phones. */
    public function changePassword(Driver $driver, string $current, string $new): void
    {
        if (! Hash::check($current, $driver->password)) {
            throw new BusinessRuleException(__('messages.driver.current_password_wrong'), 422);
        }

        DB::transaction(function () use ($driver, $new) {
            $driver->forceFill(['password' => $new])->save();
            $currentId = $driver->currentAccessToken()?->id;
            $driver->tokens()->when($currentId, fn ($query) => $query->whereKeyNot($currentId))->delete();
            $tokens = app(DeviceTokenService::class);
            $currentId ? $tokens->keepOnlySession($driver, (int) $currentId) : $tokens->deactivateAll($driver);
        });
    }

    public function updateProfile(Driver $driver, array $data): Driver
    {
        $driver->update(array_intersect_key($data, array_flip(self::EDITABLE_PROFILE_FIELDS)));

        return $driver->fresh(['city']);
    }

    public function hasActiveDelivery(Driver $driver): bool
    {
        return $driver->activeOrders()->exists();
    }

    public function setAvailability(Driver $driver, string $availability): Driver
    {
        if (! in_array($availability, [Driver::AVAILABILITY_AVAILABLE, Driver::AVAILABILITY_OFFLINE], true)) {
            throw new BusinessRuleException(__('validation.in', ['attribute' => 'availability']), 422);
        }

        $driver = DB::transaction(function () use ($driver, $availability) {
            $driver = Driver::query()->lockForUpdate()->findOrFail($driver->getKey());

            if ($availability === Driver::AVAILABILITY_OFFLINE && $driver->activeOrders()->exists()) {
                throw new BusinessRuleException(__('messages.driver.cannot_go_offline_with_active_delivery'), 409);
            }

            $driver->forceFill(['availability' => $availability])->save();

            return $driver->fresh(['city']);
        });

        // Live driver lists and maps (2026-11-16).
        Realtime::admin('driver.status_changed', (int) $driver->id);

        // Delivery offers (dispatch B3, 2026-11-10), after the driver's lock is
        // released (offers lock order -> offer -> driver). No-ops while offers are off.
        if (DeliveryOfferService::enabled()) {
            $availability === Driver::AVAILABILITY_OFFLINE
                ? app(DeliveryOfferService::class)->cancelPendingForDriver($driver)
                : RecoverDeliveryDispatch::dispatch();
        }

        return $driver;
    }
}
