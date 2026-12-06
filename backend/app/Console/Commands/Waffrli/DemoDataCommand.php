<?php

namespace App\Console\Commands\Waffrli;

use App\Models\DemoRecord;
use App\Models\Driver;
use App\Models\Order;
use App\Models\User;
use App\Services\Currency\OperationalMoney;
use App\Services\Demo\DemoDataPurger;
use App\Services\Demo\DemoRegistry;
use App\Support\Demo\DemoData;
use App\Support\Money\Denomination;
use Brick\Math\BigDecimal;
use Database\Seeders\HamaDemo\HamaDemoSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * WAFFRLI (2026-12-06) — the Hama DEMO data (see HamaDemoSeeder), on the
 * real Hama catalogue, managed as one reversible unit:
 *
 *   php artisan waffrli:demo-data status
 *   php artisan waffrli:demo-data seed   [--rate=<stored rate>] [--confirm-production]
 *   php artisan waffrli:demo-data credentials [--drivers=5] [--confirm-production]
 *   php artisan waffrli:demo-data purge  [--confirm-production]
 *
 * - seed: idempotent (a re-run adds only what is missing, never a second
 *   copy); refuses without the licensed photo library on the media disk;
 *   prices use the exchange rate stored in the database, which must be
 *   the approved one (WAFFRLI_APPROVED_OPERATIONAL_RATE) or be confirmed
 *   with --rate. Nothing is broadcast, pushed or sent while seeding.
 * - credentials: gives demo drivers 1..N a new random password and writes
 *   them to a file on the private disk of THIS server (never printed,
 *   never committed). Demo customers sign in with the demo login code
 *   (WAFFRLI_DEMO_LOGIN_ENABLED / WAFFRLI_DEMO_LOGIN_CODE, server only).
 * - purge: removes exactly the registered demo data and restores the real
 *   values it changed (App\Services\Demo\DemoDataPurger).
 * - In production every action that writes needs --confirm-production.
 */
class DemoDataCommand extends Command
{
    protected $signature = 'waffrli:demo-data
        {action : status, seed, credentials or purge}
        {--rate= : Confirms the exchange rate stored in the database (displayed pounds per base unit), when no approved rate is configured}
        {--drivers=5 : credentials: how many demo drivers get a password}
        {--confirm-production : Required to write demo data in the production environment}';

    protected $description = 'Seed, inspect, give test credentials to, or remove the Hama demo data (demo menus, customers, drivers, orders, PLUS)';

    public const CREDENTIALS_DIR = 'demo/credentials';

    public function handle(): int
    {
        $action = (string) $this->argument('action');
        if (! in_array($action, ['status', 'seed', 'credentials', 'purge'], true)) {
            $this->error('Action must be status, seed, credentials or purge.');

            return self::INVALID;
        }
        if ($action !== 'status' && app()->environment('production') && ! $this->option('confirm-production')) {
            $this->error("This is the production environment: re-run with --confirm-production to {$action} the demo data.");

            return self::FAILURE;
        }

        try {
            return match ($action) {
                'status' => $this->status(),
                'seed' => $this->seed(),
                'credentials' => $this->credentials(),
                'purge' => $this->purge(),
            };
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    protected function status(): int
    {
        $byType = DemoRecord::query()->selectRaw('model_type, action, count(*) as n')->groupBy('model_type', 'action')->get();
        $this->table(['Record type', 'Action', 'Count'], $byType->map(fn ($r) => [class_basename($r->model_type), $r->action, $r->n])->all());
        $this->line('Demo orders: '.Order::query()->where('order_number', 'like', HamaDemoSeeder::ORDER_PREFIX.'%')->count()
            .' · demo customers: '.User::query()->where('email', 'like', '%@'.DemoData::EMAIL_DOMAIN)->count()
            .' · demo drivers: '.Driver::query()->where('phone', 'like', DemoData::PHONE_PREFIX.'%')->count());
        $this->line('Demo figures in reports: '.(DemoData::inReports() ? 'included' : 'excluded').' (WAFFRLI_DEMO_DATA_IN_REPORTS)'
            .' · demo login code: '.(config('waffrli.demo.login.enabled') ? 'enabled' : 'disabled').' (WAFFRLI_DEMO_LOGIN_ENABLED)');

        return self::SUCCESS;
    }

    protected function seed(): int
    {
        OperationalMoney::flush();
        $this->assertRate();
        $seeder = app(HamaDemoSeeder::class);
        $seeder->setContainer(app())->setCommand($this);
        $started = microtime(true);
        $seeder->__invoke();
        app(DemoRegistry::class)->forget();

        $this->info(sprintf('Demo data seeded in %.0f s.', microtime(true) - $started));
        $this->table(['Added in this run', 'Count'], collect($seeder->counts)->map(fn ($n, $k) => [$k, $n])->values()->all());
        if ($seeder->adjustedPrices !== []) {
            $this->line('Prices moved to the nearest exactly storable amount (first 50): '.implode('; ', $seeder->adjustedPrices));
        }
        foreach ($seeder->warnings as $warning) {
            $this->warn($warning);
        }
        $this->status();

        return self::SUCCESS;
    }

    /** The stored exchange rate must be the approved one, or confirmed with --rate (as waffrli:catalog-products). */
    protected function assertRate(): void
    {
        $operational = OperationalMoney::currency();
        if ($operational === null || OperationalMoney::rate() === null) {
            throw new RuntimeException('No operational currency with a stored exchange rate.');
        }
        if (OperationalMoney::sameAsBase()) {
            return;
        }
        $rate = (string) Denomination::presentRate(OperationalMoney::rate(), $operational);
        $this->line('Exchange rate stored in the database: 1 '.OperationalMoney::base()->code." = {$rate} {$operational->code}");
        $confirmed = $this->option('rate');
        if ($confirmed !== null && $confirmed !== '') {
            if (! is_numeric($confirmed) || BigDecimal::of((string) $confirmed)->compareTo(BigDecimal::of($rate)) !== 0) {
                throw new RuntimeException("--rate={$confirmed} is not the rate stored in the database ({$rate}). Nothing was written.");
            }
        } elseif (! OperationalMoney::rateApproved()) {
            throw new RuntimeException("The stored rate is not the approved one (WAFFRLI_APPROVED_OPERATIONAL_RATE). Check it in the admin panel, then confirm it with --rate={$rate}.");
        }
    }

    protected function credentials(): int
    {
        $count = max(1, min(HamaDemoSeeder::DRIVERS, (int) $this->option('drivers')));
        $lines = ['# WAFFRLI demo test accounts — generated '.now()->toIso8601String().' on this server.',
            '# Keep this file private. Do not commit or share it. Re-running the command replaces these passwords.', '',
            '## Demo drivers (driver app: phone + password)'];
        foreach (range(1, $count) as $n) {
            $driver = Driver::query()->where('phone', HamaDemoSeeder::driverPhone($n))->first();
            if (! $driver || ! DemoData::isDemoDriver($driver)) {
                throw new RuntimeException('Demo drivers are missing: run `waffrli:demo-data seed` first.');
            }
            $password = Str::password(16, symbols: false);
            $driver->forceFill(['password' => Hash::make($password)])->save();
            $lines[] = "{$driver->phone}  {$password}  ({$driver->name}, ".($driver->is_active ? $driver->availability : 'inactive').')';
        }
        $lines[] = '';
        $lines[] = '## Demo customers (customer app: phone + demo login code)';
        $lines[] = '# Sign-in works only with WAFFRLI_DEMO_LOGIN_ENABLED=true and the 6–8 digit WAFFRLI_DEMO_LOGIN_CODE set in';
        $lines[] = '# this server\'s environment file (only for these fictional +1 202 555 numbers; no SMS is sent).';
        foreach ([1, 2, 3, 10, 21, 30] as $n) {
            $lines[] = HamaDemoSeeder::customerPhone($n).'  ('.(User::query()->where('email', HamaDemoSeeder::customerEmail($n))->value('name') ?? 'missing').')';
        }
        $path = self::CREDENTIALS_DIR.'/hama-demo-accounts.txt';
        Storage::disk('local')->put($path, implode("\n", $lines)."\n");
        @chmod(Storage::disk('local')->path($path), 0600);

        $this->info("Passwords for {$count} demo drivers were set and written to the private storage of this server:");
        $this->line('  '.Storage::disk('local')->path($path));
        $this->line('Nothing was printed here. Read the file on the server; delete it when you are done.');

        return self::SUCCESS;
    }

    protected function purge(): int
    {
        $purger = app(DemoDataPurger::class);
        $purger->purge();
        app(DemoRegistry::class)->forget();
        Storage::disk('local')->delete(self::CREDENTIALS_DIR.'/hama-demo-accounts.txt');

        $this->info('Demo data removed.');
        $this->table(['Table', 'Rows'], collect($purger->deleted)->map(fn ($n, $t) => [$t, $n])->values()->all());
        foreach (array_merge($purger->kept, $purger->notes) as $line) {
            $this->warn($line);
        }

        return self::SUCCESS;
    }
}
