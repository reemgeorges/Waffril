<?php

/*
 * WAFFRLI phase 6 (2026-12-26) — one competitor of a REAL race around an
 * order's preparation (tests/Feature/StoreApp/FulfilmentConcurrencyTest.php)
 * or its cancellation (tests/Feature/Customer/CustomerCancellationConcurrencyTest.php).
 * A separate PHP process against the isolated MySQL test database; waits for
 * a shared start instant and prints one JSON line. Test-only.
 *
 *   php fulfilment_race_worker.php <action[:argument][@milliseconds after the start]> <orderId> <actorId> <startAtMicrotime>
 */

use App\Exceptions\BusinessRuleException;
use App\Models\Admin;
use App\Models\Driver;
use App\Models\Order;
use App\Models\RestaurantPaymentClaim;
use App\Models\Store;
use App\Models\StoreAccount;
use App\Models\User;
use App\Services\Customer\CustomerOrderService;
use App\Services\Driver\DriverDeliveryService;
use App\Services\Driver\DriverSettlementRequestService;
use App\Services\Driver\DriverTripService;
use App\Services\Driver\RestaurantPaymentClaimService;
use App\Services\Driver\RestaurantPaymentHoldService;
use App\Services\Driver\RestaurantPaymentService;
use App\Services\Fulfilment\FulfilmentMonitor;
use App\Services\Fulfilment\FulfilmentService;
use App\Services\Order\OrderAdminService;
use App\Services\StoreApp\StoreAccountService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Str;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (config('database.default') !== 'mysql' || ! in_array(config('database.connections.mysql.database'), ['waffrli_test', 'waffrli_testing'], true)) {
    fwrite(STDOUT, json_encode(['ok' => false, 'error' => 'refusing: not an isolated test database']).PHP_EOL);
    exit(2);
}

[, $task, $orderId, $actorId, $startAt] = $argv;
[$task, $delay] = array_pad(explode('@', $task, 2), 2, '0');
$startAt = (float) $startAt + ((int) $delay) / 1000;
[$action, $argument] = array_pad(explode(':', $task, 2), 2, null);
$fulfilment = app(FulfilmentService::class);
$orders = app(OrderAdminService::class);
$order = Order::query()->find((int) $orderId);
$revision = $order?->fulfilment?->revision; // what this competitor saw before the race
$actor = match ($action) {
    'confirm', 'reject', 'ready', 'extend', 'hand_over', 'pack' => StoreAccount::query()->findOrFail((int) $actorId),
    'pickup', 'arrive', 'restaurant_payment', 'claim', 'deliver', 'return', 'settle_request' => Driver::query()->findOrFail((int) $actorId),
    'customer_cancel', 'customer_request' => User::query()->findOrFail((int) $actorId),
    default => Admin::query()->findOrFail((int) $actorId),
};

while (microtime(true) < (float) $startAt) {
    usleep(200);
}
$started = microtime(true);

try {
    $result = match ($action) {
        'approve' => $orders->accept($order, $actor, $argument !== null ? (int) $argument : null)->status->value,
        'confirm' => $fulfilment->confirmByStore($actor, (int) $orderId, (int) $argument, null)->status->value,
        'admin_confirm' => $fulfilment->confirmOnBehalf($order, $actor, (int) $argument)->status->value,
        'reject' => $fulfilment->rejectByStore($actor, (int) $orderId, ['reason' => 'product_unavailable'], null)->status->value,
        'extend' => $fulfilment->changeEstimateByStore($actor, (int) $orderId, 'add', (int) $argument, null, $revision, null)->status->value,
        // pack:{base64 json {lines, expected_version}}
        'pack' => $fulfilment->setPackedByStore($actor, (int) $orderId, ($pack = json_decode(base64_decode((string) $argument), true))['lines'], $pack['expected_version'] ?? null)['packing']['version'],
        'take_over' => $fulfilment->takeOver($order, $actor, 'race test')->status->value,
        'ready' => $fulfilment->markReadyByStore($actor, (int) $orderId, null)->status->value,
        'cancel' => $orders->cancelByAdmin($order, $actor, ['reason_code' => 'other'])->id > 0 ? 'cancelled' : 'none',
        'cancel_after_pickup' => $orders->cancelByAdmin($order, $actor, ['reason_code' => 'other', 'driver_handling' => $argument])->id > 0 ? 'cancelled' : 'none',
        'customer_cancel' => app(CustomerOrderService::class)->cancel($actor, (int) $orderId, null)->status->value,
        'customer_request' => app(CustomerOrderService::class)->requestCancellation($actor, (int) $orderId, null)->status,
        'assign' => $orders->assignDriver($order, Driver::query()->findOrFail((int) $argument), $actor)->status->value,
        'deliver' => app(DriverDeliveryService::class)->deliver($actor, (int) $orderId, (string) $argument, null, null)->status->value,
        'return' => 'trip-'.app(DriverTripService::class)->startReturn($actor, json_decode(base64_decode((string) $argument), true))->id,
        'settle_request' => app(DriverSettlementRequestService::class)->request($actor)['outcome'],
        'hand_over' => $fulfilment->handOverByStore($actor, (int) $orderId, (string) $argument, true, null)->status->value,
        'hand_over_admin' => $fulfilment->handOverByAdmin($order, $actor, (string) $argument, null, true)->status->value,
        'pickup' => app(DriverDeliveryService::class)->pickUp($actor, (int) $orderId)->status->value,
        'restaurant_payment' => app(RestaurantPaymentService::class)->confirm($actor, (int) $orderId, (string) $argument, null, null)['replayed'] ? 'replayed' : 'confirmed',
        'claim' => app(RestaurantPaymentClaimService::class)->submit($actor, (int) $orderId, (string) $argument, null, (string) Str::uuid(), null, null)['replayed'] ? 'replayed' : 'submitted',
        'claim_approve' => app(RestaurantPaymentClaimService::class)->approve(RestaurantPaymentClaim::query()->findOrFail((int) $argument), $actor)->status,
        'claim_reject' => app(RestaurantPaymentClaimService::class)->reject(RestaurantPaymentClaim::query()->findOrFail((int) $argument), $actor, 'race')->status,
        'check_clear' => (function () use ($order, $actor) {
            app(RestaurantPaymentHoldService::class)->clear($order, $actor, 'race');

            return 'cleared';
        })(),
        'sweep' => app(FulfilmentMonitor::class)->sweep()['processed'],
        'provision' => app(StoreAccountService::class)->provision(Store::query()->findOrFail((int) $orderId), ['name' => 'Race', 'role' => 'manager', 'all_branches' => true, 'language' => 'en'], $actor, $argument)->account->id,
    };
    fwrite(STDOUT, json_encode(['ok' => true, 'action' => $action, 'result' => $result, 'started' => $started, 'finished' => microtime(true)]).PHP_EOL);
} catch (BusinessRuleException $e) {
    fwrite(STDOUT, json_encode(['ok' => false, 'action' => $action, 'status' => $e->getStatus(), 'code' => $e->errorCode, 'started' => $started, 'finished' => microtime(true)]).PHP_EOL);
} catch (Throwable $e) {
    fwrite(STDOUT, json_encode(['ok' => false, 'action' => $action, 'error' => get_class($e).': '.$e->getMessage()]).PHP_EOL);
}
