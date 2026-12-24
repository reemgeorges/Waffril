<?php

namespace Tests\Feature\Customer;

use App\Models\AdminAuditLog;
use App\Models\Otp;
use App\Models\User;
use App\Models\UserAddress;
use App\Services\Customer\Auth\PhoneOtpService;
use App\Services\Customer\CustomerAccountService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\WaffrliFixtures;
use Tests\TestCase;

/**
 * WAFFRLI phase 6 (2026-12-24) — account recovery and the personal data
 * cleanup at the same instant, in separate PHP processes on real MySQL row
 * locks: exactly one wins and the account is never half restored / half
 * erased. Runs only against the ISOLATED waffrli_test database:
 *
 *   DB_CONNECTION=mysql DB_DATABASE=waffrli_test php artisan test --group mysql
 */
#[Group('mysql')]
class PersonalDataCleanupConcurrencyTest extends TestCase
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

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'mysql' && DB::connection()->getDatabaseName() === 'waffrli_test') {
            DB::table('otps')->delete(); // the rollback of the OTP migration refuses rows without an account
        }
        parent::tearDown();
    }

    /** A closed account and a valid recovery code; the test clock is the exact second of the deadline, when both are allowed. */
    private function closedAccount(): array
    {
        $this->travelTo(now()->startOfSecond());
        $user = $this->customer();
        $phone = $user->phone;
        UserAddress::create(['user_id' => $user->id, 'city_id' => $this->city()->id, 'address_line' => 'Test street', 'lat' => 33.51, 'lng' => 36.31, 'is_default' => true]);
        app(CustomerAccountService::class)->requestDeletion($user);
        $this->travelTo(User::withTrashed()->findOrFail($user->id)->recovery_until);
        Otp::create(['verifiable_type' => PhoneOtpService::TYPE, 'verifiable_id' => null, 'purpose' => PhoneOtpService::PURPOSE_RECOVERY, 'channel' => 'sms',
            'destination_hash' => PhoneOtpService::phoneHash($phone), 'code_hash' => Hash::make('123456'), 'attempts' => 0, 'max_attempts' => 5, 'expires_at' => now()->addMinutes(10)]);

        return [$user, $phone];
    }

    /** @return list<array<string, mixed>> */
    private function race(array $actions, User $user, string $phone): array
    {
        $startAt = microtime(true) + 1.5;
        $processes = [];
        foreach ($actions as $action => $delay) {
            $pipes = [];
            $process = proc_open([PHP_BINARY, base_path('tests/Support/Concurrency/account_race_worker.php'), explode('#', $action)[0], (string) $user->id, $phone, '123456',
                sprintf('%.6F', $startAt + $delay), now()->toDateTimeString()], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path());
            $this->assertIsResource($process);
            $processes[] = [$process, $pipes];
        }

        return array_map(function (array $entry) {
            [$process, $pipes] = $entry;
            [$out, $err] = [stream_get_contents($pipes[1]), stream_get_contents($pipes[2])];
            proc_close($process);
            $decoded = json_decode(trim((string) collect(explode("\n", trim((string) $out)))->last()), true);
            $this->assertIsArray($decoded, "Worker output was not JSON: {$out} {$err}");
            $this->assertArrayNotHasKey('error', $decoded, 'Unexpected worker failure: '.($decoded['error'] ?? ''));

            return $decoded;
        }, $processes);
    }

    public function test_recovery_and_cleanup_at_the_same_instant_leave_exactly_one_outcome(): void
    {
        $outcomes = [];
        // Different head starts so that each side gets the lock first in some rounds (the OTP check is slow).
        foreach ([0.0, 0.05, 0.15, 0.3, 0.6, 1.0] as $headStart) {
            [$user, $phone] = $this->closedAccount();
            [$recover, $clean] = $this->race(['recover' => 0.0, 'clean' => $headStart], $user, $phone);
            $after = User::withTrashed()->findOrFail($user->id);
            $audits = AdminAuditLog::query()->where('action', 'customer.anonymized')->where('auditable_id', $user->id)->count();
            if ($recover['ok']) {
                $this->assertSame(['not_deleted'], $clean['result']);
                $this->assertSame([false, null, $phone, 1, 0], [$after->trashed(), $after->anonymized_at, $after->phone, $after->addresses()->count(), $audits]);
                $outcomes[] = 'recovered';
            } else {
                $this->assertSame('anonymized', $clean['result']);
                $this->assertContains($recover['result'], [409, 422]); // no account / the code was erased with it
                $this->assertSame([true, null, 0, 0, 1], [$after->trashed(), $after->phone, UserAddress::withTrashed()->where('user_id', $user->id)->count(), $after->tokens()->count(), $audits]);
                $this->assertNotNull($after->anonymized_at);
                $outcomes[] = 'anonymized';
            }
        }
        $this->assertCount(2, array_unique($outcomes), 'Both orders of the race must have been exercised: '.implode(', ', $outcomes));
    }

    public function test_two_cleanup_runs_at_the_same_instant_process_the_account_once(): void
    {
        [$user, $phone] = $this->closedAccount();
        $results = $this->race(['command#1' => 0.0, 'command#2' => 0.0, 'clean' => 0.0], $user, $phone);
        $this->assertSame(['finished', 'finished'], array_column(array_slice($results, 0, 2), 'result'));
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'customer.anonymized')->where('auditable_id', $user->id)->count());
        $this->assertNotNull(User::withTrashed()->findOrFail($user->id)->anonymized_at);
    }
}
