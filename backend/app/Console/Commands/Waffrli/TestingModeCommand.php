<?php

namespace App\Console\Commands\Waffrli;

use App\Models\User;
use App\Services\Testing\TestingReadiness;
use App\Support\Testing\TestingMode;
use Illuminate\Console\Command;

/**
 * WAFFRLI (2026-12-07) — READ-ONLY report of testing mode and of everything
 * that can stop a test order (App\Services\Testing\TestingReadiness).
 * It changes nothing: the switch and the test accounts are managed in the
 * admin panel (Testing mode / Customers). No phone number is printed.
 */
class TestingModeCommand extends Command
{
    protected $signature = 'waffrli:testing-mode {action=status : status}';

    protected $description = 'Show testing mode state and what could block a test order (read only)';

    public function handle(): int
    {
        if ($this->argument('action') !== 'status') {
            $this->error('Only "status" exists: testing mode is managed in the admin panel.');

            return self::INVALID;
        }
        $this->line('Testing mode: '.(TestingMode::enabled() ? 'ON' : 'off').' · authorised test customers: '.User::query()->where('is_test_account', true)->count());
        $checks = TestingReadiness::checks();
        $this->table(['Check', 'OK', 'Detail'], array_map(fn ($c) => [$c['key'], $c['ok'] ? 'yes' : 'NO', $c['detail']], $checks));

        return collect($checks)->every(fn ($c) => $c['ok']) ? self::SUCCESS : self::FAILURE;
    }
}
