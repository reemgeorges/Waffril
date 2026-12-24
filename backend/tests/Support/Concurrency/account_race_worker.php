<?php

/*
 * WAFFRLI phase 6 (2026-12-24) — one competitor of the account recovery /
 * personal data cleanup race (tests/Feature/Customer/PersonalDataCleanupConcurrencyTest.php).
 * A separate PHP process against the isolated MySQL test database; waits for
 * a shared start instant and prints one JSON line. Test-only.
 *
 *   php account_race_worker.php <recover|clean|command> <userId> <phone> <otp> <startAtMicrotime> <testNow>
 */

use App\Exceptions\BusinessRuleException;
use App\Services\Customer\Auth\CustomerAuthService;
use App\Services\Customer\CustomerAccountService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Date;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (config('database.default') !== 'mysql' || config('database.connections.mysql.database') !== 'waffrli_test') {
    fwrite(STDOUT, json_encode(['ok' => false, 'error' => 'refusing: not the isolated waffrli_test database']).PHP_EOL);
    exit(2);
}
[, $action, $userId, $phone, $otp, $startAt, $testNow] = $argv;
Date::setTestNow($testNow);
config(['waffrli.customer.personal_data_cleanup.enabled' => true]);

while (microtime(true) < (float) $startAt) {
    usleep(200);
}
$started = microtime(true);

try {
    $result = match ($action) {
        'recover' => app(CustomerAuthService::class)->recover($phone, $otp, ['device_id' => 'race'], null)['user']->id === (int) $userId ? 'recovered' : 'wrong user',
        'clean' => app(CustomerAccountService::class)->anonymizeExpired((int) $userId)['blockers'] ?: 'anonymized',
        'command' => Artisan::call('waffrli:anonymize-closed-accounts') === 0 ? 'finished' : 'failed',
    };
    fwrite(STDOUT, json_encode(['ok' => true, 'action' => $action, 'result' => $result, 'started' => $started, 'finished' => microtime(true)]).PHP_EOL);
} catch (BusinessRuleException $e) {
    fwrite(STDOUT, json_encode(['ok' => false, 'action' => $action, 'result' => $e->getStatus(), 'started' => $started, 'finished' => microtime(true)]).PHP_EOL);
} catch (Throwable $e) {
    fwrite(STDOUT, json_encode(['ok' => false, 'action' => $action, 'error' => get_class($e).': '.$e->getMessage()]).PHP_EOL);
}
