<?php

/*
 * WAFFRLI (2026-12-29) — one competitor of the driver sign-in race
 * (tests/Feature/Driver/DriverSessionConcurrencyTest.php). A separate PHP
 * process against the isolated MySQL test database; waits for a shared start
 * instant and prints one JSON line. Test-only.
 *
 *   php driver_session_race_worker.php <login|takeover> <phone> <secret> <installationId> <startAtMicrotime>
 */

use App\Exceptions\BusinessRuleException;
use App\Services\Driver\DriverAccountService;
use App\Services\Driver\DriverSessionService;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (config('database.default') !== 'mysql' || config('database.connections.mysql.database') !== 'waffrli_test') {
    fwrite(STDOUT, json_encode(['ok' => false, 'error' => 'refusing: not the isolated waffrli_test database']).PHP_EOL);
    exit(2);
}
[, $action, $phone, $secret, $installation, $startAt] = $argv;

while (microtime(true) < (float) $startAt) {
    usleep(200);
}

try {
    $action === 'login'
        ? app(DriverAccountService::class)->login($phone, $secret, 'race', $installation !== '-' ? $installation : null)
        : app(DriverSessionService::class)->takeOver($secret, $installation, 'race');
    fwrite(STDOUT, json_encode(['ok' => true, 'result' => 'signed_in']).PHP_EOL);
} catch (BusinessRuleException $e) {
    fwrite(STDOUT, json_encode(['ok' => false, 'result' => $e->errorCode]).PHP_EOL);
} catch (Throwable $e) {
    fwrite(STDOUT, json_encode(['ok' => false, 'error' => get_class($e).': '.$e->getMessage()]).PHP_EOL);
}
