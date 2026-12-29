<?php

namespace Tests\Feature\Driver;

use App\Exceptions\BusinessRuleException;
use App\Models\Driver;
use App\Models\DriverSession;
use App\Services\Driver\DriverAccountService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\WaffrliFixtures;
use Tests\TestCase;

/**
 * WAFFRLI (2026-12-29) — simultaneous driver sign-ins in separate PHP
 * processes on real MySQL row locks: one device ends up signed in, never two.
 * Runs only against the ISOLATED waffrli_test database:
 *
 *   DB_CONNECTION=mysql DB_DATABASE=waffrli_test php artisan test --group mysql
 */
#[Group('mysql')]
class DriverSessionConcurrencyTest extends TestCase
{
    use DatabaseMigrations {
        runDatabaseMigrations as migrateIsolatedDatabase;
    }
    use WaffrliFixtures;

    public function runDatabaseMigrations(): void
    {
        if (config('database.default') === 'mysql' && config('database.connections.mysql.database') === 'waffrli_test') {
            $this->migrateIsolatedDatabase();
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'mysql' || DB::connection()->getDatabaseName() !== 'waffrli_test') {
            $this->markTestSkipped('NOT RUN: requires the isolated MySQL 8 test database waffrli_test.');
        }
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string}>  $workers  action, secret, installation
     * @return list<string> sorted outcomes
     */
    private function race(Driver $driver, array $workers): array
    {
        $startAt = sprintf('%.6F', microtime(true) + 1.5);
        $processes = array_map(function (array $worker) use ($driver, $startAt) {
            $pipes = [];
            $process = proc_open([PHP_BINARY, base_path('tests/Support/Concurrency/driver_session_race_worker.php'), $worker[0], $driver->phone, $worker[1], $worker[2], $startAt],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path());
            $this->assertIsResource($process);

            return [$process, $pipes];
        }, $workers);
        $results = array_map(function (array $entry) {
            [$process, $pipes] = $entry;
            [$out, $err] = [stream_get_contents($pipes[1]), stream_get_contents($pipes[2])];
            proc_close($process);
            $decoded = json_decode(trim((string) collect(explode("\n", trim((string) $out)))->last()), true);
            $this->assertIsArray($decoded, "Worker output was not JSON: {$out} {$err}");
            $this->assertArrayNotHasKey('error', $decoded, 'Unexpected worker failure: '.($decoded['error'] ?? ''));

            return $decoded['result'];
        }, $processes);
        sort($results);
        // Whatever the order was: exactly one token and one active session.
        $this->assertSame([1, 1], [$driver->tokens()->count(), DriverSession::query()->where('active_driver_id', $driver->id)->count()]);

        return $results;
    }

    private function takeoverToken(Driver $driver, string $installation): string
    {
        try {
            app(DriverAccountService::class)->login($driver->phone, 'secret-password', 'race', $installation);
        } catch (BusinessRuleException $e) {
            return $e->current['takeover']['token'];
        }
        $this->fail('Expected a conflict.');
    }

    public function test_simultaneous_sign_ins_and_takeovers_leave_one_session(): void
    {
        $driver = $this->driver($this->city());
        foreach (range(1, 3) as $round) {
            // Three devices sign in at the same instant: one gets in, the others are asked.
            $driver->tokens()->delete();
            $this->assertSame(['driver_active_session_exists', 'driver_active_session_exists', 'signed_in'], $this->race($driver, array_map(
                fn (string $d) => ['login', 'secret-password', "installation-{$d}-{$round}"], ['aaaa', 'bbbb', 'cccc'])));

            // The same confirmation sent twice (double tap, replay) works once.
            $token = $this->takeoverToken($driver, 'installation-dddd');
            $this->assertSame(['driver_takeover_invalid', 'signed_in'], $this->race($driver, [['takeover', $token, 'installation-dddd'], ['takeover', $token, 'installation-dddd']]));

            // Two devices confirm at the same instant: the second one's question is out of date.
            [$e, $f] = [$this->takeoverToken($driver, 'installation-eeee'), $this->takeoverToken($driver, 'installation-ffff')];
            $this->assertSame(['driver_takeover_invalid', 'signed_in'], $this->race($driver, [['takeover', $e, 'installation-eeee'], ['takeover', $f, 'installation-ffff']]));
        }
    }
}
