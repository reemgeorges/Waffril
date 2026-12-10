<?php

use App\Http\Controllers\Driver\DriverAuthController;
use App\Http\Controllers\Driver\DriverAvailabilityController;
use App\Http\Controllers\Driver\DriverCashController;
use App\Http\Controllers\Driver\DriverDistanceController;
use App\Http\Controllers\Driver\DriverLocationController;
use App\Http\Controllers\Driver\DriverNotificationController;
use App\Http\Controllers\Driver\DriverOfferController;
use App\Http\Controllers\Driver\DriverOrderController;
use Illuminate\Support\Facades\Route;

/*
 * WAFFRLI driver API (2026-11-02) — /api/v1/driver/*.
 *
 * Only `login` is public (throttled). Everything else requires a DRIVER
 * Sanctum token: `auth:driver` + `guard.identity:driver` (customer and
 * admin tokens are rejected) + `driver.active` (deactivated or deleted
 * drivers lose access). Drivers are created by admins; there is no
 * self-registration route.
 */
Route::prefix('driver')->group(function () {
    Route::post('login', [DriverAuthController::class, 'login'])->middleware('throttle:driver-login');

    Route::middleware(['auth:driver', 'guard.identity:driver', 'driver.active', 'throttle:driver-api'])->group(function () {
        Route::post('logout', [DriverAuthController::class, 'logout']);
        Route::post('broadcasting/auth', \App\Http\Controllers\Realtime\BroadcastAuthController::class);
        Route::get('me', [DriverAuthController::class, 'me']);
        Route::patch('profile', [DriverAuthController::class, 'updateProfile']);
        Route::post('password', [DriverAuthController::class, 'changePassword']);

        Route::get('availability', [DriverAvailabilityController::class, 'show']);
        Route::patch('availability', [DriverAvailabilityController::class, 'update']);

        Route::get('orders/active', [DriverOrderController::class, 'active']);
        Route::get('orders/history', [DriverOrderController::class, 'history']);
        Route::get('orders/{order}', [DriverOrderController::class, 'show'])->whereNumber('order');
        Route::post('orders/{order}/pickup', [DriverOrderController::class, 'pickup'])->whereNumber('order');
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

        Route::get('device-tokens', [\App\Http\Controllers\Push\DeviceTokenController::class, 'index']);
        Route::post('device-tokens', [\App\Http\Controllers\Push\DeviceTokenController::class, 'store']);
        Route::patch('device-tokens/{deviceToken}', [\App\Http\Controllers\Push\DeviceTokenController::class, 'update'])->whereNumber('deviceToken');
        Route::delete('device-tokens/{deviceToken}', [\App\Http\Controllers\Push\DeviceTokenController::class, 'destroy'])->whereNumber('deviceToken');

        Route::get('notifications', [DriverNotificationController::class, 'index']);
        Route::post('notifications/read', [DriverNotificationController::class, 'markManyRead']);
        Route::post('notifications/{notification}/read', [DriverNotificationController::class, 'markRead'])->whereUuid('notification');
    });
});
