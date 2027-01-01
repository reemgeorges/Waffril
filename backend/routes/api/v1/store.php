<?php

use App\Http\Controllers\AppVersion\AppVersionController;
use App\Http\Controllers\Push\DeviceTokenController;
use App\Http\Controllers\Realtime\BroadcastAuthController;
use App\Http\Controllers\Store\StoreAuthController;
use App\Http\Controllers\Store\StoreBranchController;
use App\Http\Controllers\Store\StoreNotificationController;
use App\Http\Controllers\Store\StoreOrderController;
use Illuminate\Support\Facades\Route;

/*
 * WAFFRLI Store Application (2026-12-26, phase 6) — /api/v1/store/*.
 *
 * Public: login (throttled), the version check and the support contacts.
 * Everything else requires a STORE Sanctum token: `auth:store` +
 * `guard.identity:store` (customer, driver and admin tokens are rejected) +
 * `store.usable` (deactivated or suspended accounts and switched-off stores
 * lose access at once). Until the temporary password is replaced only the
 * first group answers; the rest is 403 `password_change_required`.
 */
Route::prefix('store')->group(function () {
    Route::post('login', [StoreAuthController::class, 'login'])->middleware('throttle:store-login');
    Route::middleware('throttle:app-version')->group(function () {
        Route::get('app-version', [AppVersionController::class, 'check'])->defaults('app', 'store');
        Route::get('support', [StoreAuthController::class, 'support']);
    });

    Route::middleware(['auth:store', 'guard.identity:store', 'store.usable', 'throttle:store-api'])->group(function () {
        Route::post('logout', [StoreAuthController::class, 'logout']);
        Route::get('me', [StoreAuthController::class, 'me']);
        Route::post('password', [StoreAuthController::class, 'changePassword'])->middleware('throttle:store-password');
    });

    Route::middleware(['auth:store', 'guard.identity:store', 'store.usable:password', 'throttle:store-api'])->group(function () {
        Route::post('broadcasting/auth', BroadcastAuthController::class);
        Route::patch('profile', [StoreAuthController::class, 'updateProfile']);
        Route::get('sessions', [StoreAuthController::class, 'sessions']);
        Route::post('sessions/revoke-others', [StoreAuthController::class, 'endOtherSessions']);
        Route::delete('sessions/{session}', [StoreAuthController::class, 'endSession'])->whereNumber('session');

        Route::get('device-tokens', [DeviceTokenController::class, 'index']);
        Route::post('device-tokens', [DeviceTokenController::class, 'store']);
        Route::patch('device-tokens/{deviceToken}', [DeviceTokenController::class, 'update'])->whereNumber('deviceToken');
        Route::delete('device-tokens/{deviceToken}', [DeviceTokenController::class, 'destroy'])->whereNumber('deviceToken');

        Route::get('notifications', [StoreNotificationController::class, 'index']);
        Route::post('notifications/read', [StoreNotificationController::class, 'markManyRead']);
        Route::post('notifications/{notification}/read', [StoreNotificationController::class, 'markRead'])->whereUuid('notification');

        Route::get('dashboard', [StoreOrderController::class, 'dashboard']);
        Route::get('orders', [StoreOrderController::class, 'index']);
        Route::get('orders/{order}', [StoreOrderController::class, 'show'])->whereNumber('order');
        Route::get('orders/{order}/timeline', [StoreOrderController::class, 'timeline'])->whereNumber('order');
        Route::post('orders/{order}/confirm', [StoreOrderController::class, 'confirm'])->whereNumber('order');
        Route::post('orders/{order}/reject', [StoreOrderController::class, 'reject'])->whereNumber('order');
        Route::post('orders/{order}/issue', [StoreOrderController::class, 'issue'])->whereNumber('order');
        Route::post('orders/{order}/preparation', [StoreOrderController::class, 'estimate'])->whereNumber('order');
        Route::post('orders/{order}/ready', [StoreOrderController::class, 'ready'])->whereNumber('order');
        // 2027-01-04: packing marks shared by the store's devices.
        Route::put('orders/{order}/packed', [StoreOrderController::class, 'packed'])->whereNumber('order');
        // 2027-01-02: self-pickup; the order's code locks after 5 wrong tries (PickupService).
        Route::post('orders/{order}/handover', [StoreOrderController::class, 'handover'])->whereNumber('order');

        Route::get('branches', [StoreBranchController::class, 'index']);
        Route::post('branches/{branch}/pause', [StoreBranchController::class, 'pause'])->whereNumber('branch');
        Route::post('branches/{branch}/resume', [StoreBranchController::class, 'resume'])->whereNumber('branch');
        Route::get('branches/{branch}/products', [StoreBranchController::class, 'products'])->whereNumber('branch');
        Route::patch('branches/{branch}/products/{product}', [StoreBranchController::class, 'setProduct'])->whereNumber('branch')->whereNumber('product');
        Route::get('branches/{branch}/packages', [StoreBranchController::class, 'packages'])->whereNumber('branch');
        Route::patch('branches/{branch}/packages/{package}', [StoreBranchController::class, 'setPackage'])->whereNumber('branch')->whereNumber('package');
    });
});
