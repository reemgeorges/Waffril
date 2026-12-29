<?php

use App\Http\Controllers\AppVersion\AppVersionController;
use App\Http\Controllers\Driver\DriverAuthController;
use App\Http\Controllers\Driver\DriverAvailabilityController;
use App\Http\Controllers\Driver\DriverCashController;
use App\Http\Controllers\Driver\DriverDistanceController;
use App\Http\Controllers\Driver\DriverLocationController;
use App\Http\Controllers\Driver\DriverNotificationController;
use App\Http\Controllers\Driver\DriverOfferController;
use App\Http\Controllers\Driver\DriverOrderController;
use App\Http\Controllers\Driver\DriverRestaurantPaymentClaimController;
use App\Http\Controllers\Driver\DriverRouteController;
use App\Http\Controllers\Driver\DriverTripController;
use App\Http\Controllers\Push\DeviceTokenController;
use App\Http\Controllers\Realtime\BroadcastAuthController;
use Illuminate\Support\Facades\Route;

/*
 * WAFFRLI driver API (2026-11-02) — /api/v1/driver/*.
 *
 * Only `login`, `login/takeover`, `app-version` and `support` are public (throttled). Everything else requires a DRIVER
 * Sanctum token: `auth:driver` + `guard.identity:driver` (customer and
 * admin tokens are rejected) + `driver.active` (deactivated or deleted
 * drivers lose access). Drivers are created by admins; there is no
 * self-registration route.
 */
Route::prefix('driver')->group(function () {
    Route::post('login', [DriverAuthController::class, 'login'])->middleware('throttle:driver-login');
    // 2026-12-29: public on purpose, the single-use takeover token from login's 409 is the credential.
    Route::post('login/takeover', [DriverAuthController::class, 'takeOver'])->middleware('throttle:driver-takeover');
    // App version check (2026-12-20): public (runs before login), advisory, throttled per IP.
    Route::middleware('throttle:app-version')->get('app-version', [AppVersionController::class, 'check'])->defaults('app', 'driver');
    // Driver phase 7: public on purpose, so a driver whose account is disabled can still reach support.
    Route::middleware('throttle:app-version')->get('support', [DriverAuthController::class, 'support']);

    // 2026-12-29: outside `driver.session`, because it is how an updated app gets a device-bound session.
    // Logout stays possible for every version too.
    Route::middleware(['auth:driver', 'guard.identity:driver', 'driver.active', 'throttle:driver-api'])->group(function () {
        Route::post('session/bind', [DriverAuthController::class, 'bindSession']);
        Route::post('logout', [DriverAuthController::class, 'logout']);
    });

    Route::middleware(['auth:driver', 'guard.identity:driver', 'driver.active', 'driver.session', 'throttle:driver-api'])->group(function () {
        Route::post('broadcasting/auth', BroadcastAuthController::class);
        Route::get('me', [DriverAuthController::class, 'me']);
        Route::patch('profile', [DriverAuthController::class, 'updateProfile']);
        Route::post('password', [DriverAuthController::class, 'changePassword']);

        Route::get('availability', [DriverAvailabilityController::class, 'show']);
        Route::patch('availability', [DriverAvailabilityController::class, 'update']);

        // Trips (2026-12-20): current trip, return decision, office arrival, route, history.
        Route::get('trip', [DriverTripController::class, 'current']);
        Route::get('trips', [DriverTripController::class, 'history']);
        Route::post('trip/return', [DriverTripController::class, 'returnToOffice']);
        Route::post('trip/finish', [DriverTripController::class, 'finish']);
        Route::post('trip/arrived-office', [DriverTripController::class, 'arrivedAtOffice']);
        Route::get('trip/route', [DriverTripController::class, 'route'])->middleware('throttle:driver-route');

        Route::get('orders/active', [DriverOrderController::class, 'active']);
        Route::get('orders/history', [DriverOrderController::class, 'history']);
        Route::get('orders/{order}', [DriverOrderController::class, 'show'])->whereNumber('order');
        // Navigation route for the driver's own active order (2026-12-17); the router itself is never public.
        Route::get('orders/{order}/route', [DriverRouteController::class, 'show'])->whereNumber('order')->middleware('throttle:driver-route');
        // 2026-12-26 (phase 6): the driver reached the store (operational; idempotent).
        Route::post('orders/{order}/arrived-at-store', [DriverOrderController::class, 'arrivedAtStore'])->whereNumber('order');
        Route::post('orders/{order}/pickup', [DriverOrderController::class, 'pickup'])->whereNumber('order');
        // 2026-12-23: the driver confirms the restaurant was paid the order's restaurant payable (idempotent).
        Route::post('orders/{order}/restaurant-payment', [DriverOrderController::class, 'restaurantPayment'])->whereNumber('order');
        // 2026-12-20: driver arrived at the customer (idempotent).
        Route::post('orders/{order}/arrived', [DriverOrderController::class, 'arrived'])->whereNumber('order');
        Route::post('orders/{order}/deliver', [DriverOrderController::class, 'deliver'])->whereNumber('order');
        Route::post('orders/{order}/problems', [DriverOrderController::class, 'reportProblem'])->whereNumber('order');

        // Delivery offers (dispatch B2, 2026-11-10): the driver's own offers only.
        Route::get('offers/current', [DriverOfferController::class, 'current']);
        Route::get('offers/{offer}', [DriverOfferController::class, 'show'])->whereNumber('offer');
        Route::post('offers/{offer}/accept', [DriverOfferController::class, 'accept'])->whereNumber('offer');
        Route::post('offers/{offer}/reject', [DriverOfferController::class, 'reject'])->whereNumber('offer');

        Route::post('location', [DriverLocationController::class, 'update'])->middleware('throttle:driver-location');
        Route::get('distance/today', [DriverDistanceController::class, 'today']);

        Route::get('cash/summary', [DriverCashController::class, 'summary']);
        Route::get('cash/collections', [DriverCashController::class, 'collections']);
        Route::get('cash/settlements', [DriverCashController::class, 'settlements']);
        Route::post('cash/settlements', [DriverCashController::class, 'requestSettlement']);

        // Driver phase 7: restaurant payments made offline whose normal confirmation is no longer possible; an administrator decides.
        Route::get('restaurant-payment-claims', [DriverRestaurantPaymentClaimController::class, 'index']);
        Route::get('restaurant-payment-claims/{claim}', [DriverRestaurantPaymentClaimController::class, 'show'])->whereNumber('claim');
        Route::post('restaurant-payment-claims', [DriverRestaurantPaymentClaimController::class, 'store']);

        Route::get('device-tokens', [DeviceTokenController::class, 'index']);
        Route::post('device-tokens', [DeviceTokenController::class, 'store']);
        Route::patch('device-tokens/{deviceToken}', [DeviceTokenController::class, 'update'])->whereNumber('deviceToken');
        Route::delete('device-tokens/{deviceToken}', [DeviceTokenController::class, 'destroy'])->whereNumber('deviceToken');

        Route::get('notifications', [DriverNotificationController::class, 'index']);
        Route::post('notifications/read', [DriverNotificationController::class, 'markManyRead']);
        Route::post('notifications/{notification}/read', [DriverNotificationController::class, 'markRead'])->whereUuid('notification');
    });
});
