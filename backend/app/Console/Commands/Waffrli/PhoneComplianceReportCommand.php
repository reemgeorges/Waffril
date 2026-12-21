<?php

namespace App\Console\Commands\Waffrli;

use App\Models\Driver;
use App\Models\User;
use App\Support\Phone\PhoneNumber;
use Illuminate\Console\Command;

/**
 * WAFFRLI (2026-12-20) — read-only report of customer and driver accounts
 * whose stored phone is NOT a Syrian mobile number (+9639XXXXXXXX). Since
 * 2026-12-20 those accounts can no longer request an OTP / log in with that
 * number; nothing is changed or deleted here. Phones are printed masked.
 *
 *   php artisan waffrli:phone-compliance-report
 *   php artisan waffrli:phone-compliance-report --json
 */
class PhoneComplianceReportCommand extends Command
{
    protected $signature = 'waffrli:phone-compliance-report {--json : Print the rows as JSON}';

    protected $description = 'List customer/driver accounts whose phone is not a Syrian mobile number (read-only)';

    public function handle(): int
    {
        $rows = [];
        foreach (['customer' => User::class, 'driver' => Driver::class] as $type => $model) {
            $model::withTrashed()->whereNotNull('phone')->select(['id', 'phone', 'deleted_at'])->orderBy('id')
                ->chunk(500, function ($chunk) use (&$rows, $type) {
                    foreach ($chunk as $account) {
                        if (! PhoneNumber::isSyrianMobile((string) $account->phone)) {
                            $rows[] = [
                                'type' => $type, 'id' => $account->id, 'phone' => self::mask((string) $account->phone),
                                'normalizable_to' => ($fixed = PhoneNumber::syrianMobile((string) $account->phone)) !== null ? self::mask($fixed) : null,
                                'deleted' => $account->deleted_at !== null,
                            ];
                        }
                    }
                });
        }

        if ($this->option('json')) {
            $this->line((string) json_encode(['count' => count($rows), 'accounts' => $rows], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        if ($rows === []) {
            $this->info('Every customer and driver phone is a Syrian mobile number.');

            return self::SUCCESS;
        }
        $this->warn(count($rows).' account(s) have a phone that is not a Syrian mobile number. Nothing was changed.');
        $this->table(['Type', 'ID', 'Phone (masked)', 'Fixable as', 'Deleted'], array_map(fn ($r) => [$r['type'], $r['id'], $r['phone'], $r['normalizable_to'] ?? '—', $r['deleted'] ? 'yes' : 'no'], $rows));

        return self::SUCCESS;
    }

    private static function mask(string $phone): string
    {
        return strlen($phone) <= 6 ? str_repeat('*', strlen($phone)) : substr($phone, 0, 4).str_repeat('*', strlen($phone) - 7).substr($phone, -3);
    }
}
