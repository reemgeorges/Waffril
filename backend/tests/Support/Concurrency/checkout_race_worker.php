<?php

/*
 * WAFFRLI (2027-01-05) — one competitor of the checkout race
 * (tests/Feature/Customer/OrderNumberConcurrencyTest.php): places several
 * orders through the real CheckoutService. A separate PHP process against
 * the isolated MySQL test database; waits for a shared start instant and
 * prints one JSON line. Test-only.
 *
 *   php checkout_race_worker.php <userId> <branchId> <branchProductId> <orders> <startAtMicrotime>
 */

use App\Models\Branch;
use App\Models\User;
use App\Services\Order\CheckoutService;
use App\Services\Order\OrderNumbers;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (config('database.default') !== 'mysql' || ! in_array(config('database.connections.mysql.database'), ['waffrli_test', 'waffrli_testing'], true)) {
    fwrite(STDOUT, json_encode(['ok' => false, 'error' => 'refusing: not an isolated test database']).PHP_EOL);
    exit(2);
}

// Only 30 different references, so that the competitors really draw the same ones.
$app->instance(OrderNumbers::class, new class extends OrderNumbers
{
    protected function digits(int $length): string
    {
        return (string) (10 ** ($length - 1) + random_int(0, 29));
    }
});

[, $userId, $branchId, $branchProductId, $orders, $startAt] = $argv;
$user = User::query()->findOrFail((int) $userId);
$branch = Branch::query()->findOrFail((int) $branchId);
while (microtime(true) < (float) $startAt) {
    usleep(200);
}

$started = microtime(true);
try {
    $numbers = [];
    for ($i = 0; $i < (int) $orders; $i++) {
        $numbers[] = DB::transaction(fn () => app(CheckoutService::class)->placeOrder($user, $branch,
            [['branch_product_id' => (int) $branchProductId, 'quantity' => 1]], ['checkout_key' => (string) Str::uuid()]))->order_number;
    }
    fwrite(STDOUT, json_encode(['ok' => true, 'numbers' => $numbers, 'started' => $started, 'finished' => microtime(true)]).PHP_EOL);
} catch (Throwable $e) {
    fwrite(STDOUT, json_encode(['ok' => false, 'error' => get_class($e).': '.$e->getMessage()]).PHP_EOL);
}
