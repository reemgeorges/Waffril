<?php

use App\Http\Controllers\AppVersion\AppVersionController;
use App\Http\Controllers\City\CustomerCityController;
use App\Http\Controllers\Customer\CustomerAddressController;
use App\Http\Controllers\Customer\CustomerAuthController;
use App\Http\Controllers\Customer\CustomerCartController;
use App\Http\Controllers\Customer\CustomerCatalogController;
use App\Http\Controllers\Customer\CustomerContentController;
use App\Http\Controllers\Customer\CustomerEngagementController;
use App\Http\Controllers\Customer\CustomerHomeSliderController;
use App\Http\Controllers\Customer\CustomerNotificationController;
use App\Http\Controllers\Customer\CustomerOrderController;
use App\Http\Controllers\Customer\CustomerPlusController;
use App\Http\Controllers\Customer\CustomerProfileController;
use App\Http\Controllers\Customer\CustomerRatingController;
use App\Http\Controllers\Customer\CustomerStartupAdvertisementController;
use App\Http\Controllers\Customer\CustomerWalletController;
use App\Http\Controllers\Push\DeviceTokenController;
use App\Http\Controllers\Realtime\BroadcastAuthController;
use Illuminate\Support\Facades\Route;

/*
 * WAFFRLI customer API (2026-11-03) — /api/v1/customer/*.
 *
 * Public: phone-OTP login/registration and account recovery (throttled).
 * Everything else: `auth:user` + `guard.identity:user` (driver/admin tokens
 * rejected) + `customer.active` (suspended/deleted customers rejected).
 */
Route::prefix('customer')->group(function () {
    // Sending codes: per-IP and per-phone limits (plus OTP cooldown/send caps in PhoneOtpService).
    Route::middleware('throttle:customer-otp')->group(function () {
        Route::post('auth/otp/request', [CustomerAuthController::class, 'requestOtp']);
        Route::post('auth/recovery/request', [CustomerAuthController::class, 'requestRecovery']);
    });
    // Checking codes: per-IP limit here; per-phone verify caps and per-code attempt ceilings in PhoneOtpService.
    Route::middleware('throttle:customer-otp-verify')->group(function () {
        Route::post('auth/otp/verify', [CustomerAuthController::class, 'verifyOtp']);
        Route::post('auth/register', [CustomerAuthController::class, 'register']);
        Route::post('auth/recovery/verify', [CustomerAuthController::class, 'recover']);
    });

    // App version check (2026-12-20): public (runs before login), advisory, throttled per IP.
    Route::middleware('throttle:app-version')->get('app-version', [AppVersionController::class, 'check'])->defaults('app', 'customer');

    // OTP-screen support contacts (2026-12-07): public, throttled per IP.
    Route::middleware('throttle:customer-support')->get('auth/support', [CustomerAuthController::class, 'support']);

    // Published app content (2026-11-12): read-only, public so registration can
    // show the terms, throttled per IP. Drafts are never exposed.
    Route::middleware('throttle:customer-content')->group(function () {
        Route::get('content/terms', [CustomerContentController::class, 'terms']);
        // 2026-12-24 (phase 5): the published privacy policy (website /privacy-policy).
        Route::get('content/privacy', [CustomerContentController::class, 'privacy']);
        Route::get('content/faqs', [CustomerContentController::class, 'faqs']);
        Route::get('content/media-credits', [CustomerContentController::class, 'mediaCredits']);
    });

    Route::middleware(['auth:user', 'guard.identity:user', 'customer.active', 'throttle:customer-api'])->group(function () {
        Route::post('auth/logout', [CustomerAuthController::class, 'logout']);
        Route::post('broadcasting/auth', BroadcastAuthController::class);

        Route::get('me', [CustomerProfileController::class, 'show']);
        Route::patch('me', [CustomerProfileController::class, 'update']);
        Route::post('me/avatar', [CustomerProfileController::class, 'uploadAvatar']);
        Route::delete('me/avatar', [CustomerProfileController::class, 'deleteAvatar']);
        Route::post('me/email/verification', [CustomerProfileController::class, 'sendEmailVerification'])->middleware('throttle:6,1');
        Route::post('me/email/verify', [CustomerProfileController::class, 'verifyEmail'])->middleware('throttle:10,1');
        Route::delete('me', [CustomerProfileController::class, 'requestDeletion']);
        Route::get('context', [CustomerProfileController::class, 'context']);

        Route::get('addresses', [CustomerAddressController::class, 'index']);
        Route::post('addresses', [CustomerAddressController::class, 'store']);
        Route::patch('addresses/{address}', [CustomerAddressController::class, 'update'])->whereNumber('address');
        // 2026-12-24 (phase 5): PUT alias of the same partial update (documentation said PUT; both work).
        Route::put('addresses/{address}', [CustomerAddressController::class, 'update'])->whereNumber('address');
        Route::delete('addresses/{address}', [CustomerAddressController::class, 'destroy'])->whereNumber('address');
        Route::post('addresses/{address}/default', [CustomerAddressController::class, 'makeDefault'])->whereNumber('address');

        Route::get('cities', [CustomerCityController::class, 'active']);
        Route::post('cities/detect', [CustomerCityController::class, 'detect'])->middleware('throttle:60,1');

        // Catalog (delivery city of the selected address only).
        Route::get('sliders', CustomerHomeSliderController::class);
        // Startup advertisement (2026-12-16): one per app launch, or null.
        Route::get('startup-advertisement', CustomerStartupAdvertisementController::class);
        Route::get('store-categories', [CustomerCatalogController::class, 'storeCategories']);
        Route::get('product-categories', [CustomerCatalogController::class, 'productCategories']);
        Route::get('branches', [CustomerCatalogController::class, 'branches']);
        Route::get('branches/{branch}', [CustomerCatalogController::class, 'branch'])->whereNumber('branch');
        Route::get('branches/{branch}/products', [CustomerCatalogController::class, 'branchProducts'])->whereNumber('branch');
        Route::get('branches/{branch}/products/{product}', [CustomerCatalogController::class, 'product'])->whereNumber(['branch', 'product']);
        // 2026-12-23: store packages (bundles) offered at a branch.
        Route::get('branches/{branch}/packages', [CustomerCatalogController::class, 'packages'])->whereNumber('branch');
        Route::get('branches/{branch}/packages/{package}', [CustomerCatalogController::class, 'package'])->whereNumber(['branch', 'package']);
        // 2026-12-29: the packages of every restaurant in the delivery city.
        Route::get('packages', [CustomerCatalogController::class, 'restaurantPackages']);
        Route::get('search', [CustomerCatalogController::class, 'search'])->middleware('throttle:60,1');
        Route::get('products/featured', [CustomerCatalogController::class, 'featuredProducts']);
        Route::get('offers', [CustomerCatalogController::class, 'offers']);

        // Product favorites only (ratings belong to delivered orders).
        Route::get('favorites', [CustomerEngagementController::class, 'favorites']);
        Route::post('products/{product}/favorite', [CustomerEngagementController::class, 'addFavorite'])->whereNumber('product');
        Route::delete('products/{product}/favorite', [CustomerEngagementController::class, 'removeFavorite'])->whereNumber('product');

        // Carts (one per branch) and checkout.
        Route::get('carts', [CustomerCartController::class, 'index']);
        Route::get('carts/{cart}', [CustomerCartController::class, 'show'])->whereNumber('cart');
        Route::delete('carts/{cart}', [CustomerCartController::class, 'clear'])->whereNumber('cart');
        Route::post('cart/items', [CustomerCartController::class, 'addItem']);
        Route::patch('cart/items/{item}', [CustomerCartController::class, 'updateItem'])->whereNumber('item');
        Route::delete('cart/items/{item}', [CustomerCartController::class, 'removeItem'])->whereNumber('item');
        // 2026-12-23: store packages (bundles) in the cart.
        Route::post('cart/packages', [CustomerCartController::class, 'addPackage']);
        Route::patch('cart/packages/{line}', [CustomerCartController::class, 'updatePackage'])->whereNumber('line');
        Route::delete('cart/packages/{line}', [CustomerCartController::class, 'removePackage'])->whereNumber('line');
        Route::post('carts/{cart}/checkout', [CustomerCartController::class, 'checkout'])->whereNumber('cart')->middleware('throttle:customer-checkout');

        // Orders.
        Route::get('orders', [CustomerOrderController::class, 'index']);
        Route::get('orders/{order}', [CustomerOrderController::class, 'show'])->whereNumber('order');
        Route::put('orders/{order}/rating', [CustomerRatingController::class, 'order'])->whereNumber('order');
        Route::put('orders/{order}/driver-rating', [CustomerRatingController::class, 'driver'])->whereNumber('order');
        Route::post('orders/{order}/cancel', [CustomerOrderController::class, 'cancel'])->whereNumber('order');
        Route::post('orders/{order}/cancellation-request', [CustomerOrderController::class, 'requestCancellation'])->whereNumber('order');

        // Wallet, payments, currencies (read-only).
        Route::get('wallet', [CustomerWalletController::class, 'wallets']);
        Route::get('wallet/transactions', [CustomerWalletController::class, 'transactions']);
        Route::get('payments', [CustomerWalletController::class, 'payments']);
        Route::get('refunds', [CustomerWalletController::class, 'refunds']);
        Route::get('currencies', [CustomerWalletController::class, 'currencies']);

        // WAFFRLI PLUS.
        Route::get('plus/plans', [CustomerPlusController::class, 'plans']);
        Route::get('plus/membership', [CustomerPlusController::class, 'membership']);
        Route::get('plus/eligible-discounts', [CustomerPlusController::class, 'eligibleDiscounts']);
        Route::get('plus/requests', [CustomerPlusController::class, 'requests']);
        Route::post('plus/requests', [CustomerPlusController::class, 'submit'])->middleware('throttle:10,1');

        Route::get('notifications', [CustomerNotificationController::class, 'index']);
        Route::get('notifications/unread-count', [CustomerNotificationController::class, 'unreadCount']);
        Route::post('notifications/read', [CustomerNotificationController::class, 'markAllRead']);
        Route::post('notifications/{notification}/read', [CustomerNotificationController::class, 'markRead'])->whereUuid('notification');

        Route::get('device-tokens', [DeviceTokenController::class, 'index']);
        Route::post('device-tokens', [DeviceTokenController::class, 'store']);
        Route::patch('device-tokens/{deviceToken}', [DeviceTokenController::class, 'update'])->whereNumber('deviceToken');
        Route::delete('device-tokens/{deviceToken}', [DeviceTokenController::class, 'destroy'])->whereNumber('deviceToken');
    });
});
