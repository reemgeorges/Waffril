<?php

namespace App\Services\Demo;

use App\Models\DemoRecord;
use App\Models\Driver;
use App\Models\User;
use App\Support\Demo\DemoData;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * WAFFRLI (2026-12-06) — removes the DEMO data registered in demo_records,
 * and only that, then restores the real values the demo seeder changed.
 *
 *  - Starts from the registered records ("created") and follows the
 *    database's own foreign keys to the rows that depend on them (order
 *    items, payments, ledger rows, ratings, cycles…), deepest first.
 *  - Never deletes a real record: reaching a row of a protected table
 *    (orders, customers, drivers, stores, branches, cities, areas, admins,
 *    currencies…) that is not demo data stops that branch. The registered
 *    record it came from is then KEPT and reported (for example a demo fee
 *    rule that a real order used), and the rest is removed.
 *  - A changed real value is put back only when it still holds the value
 *    the demo seeder wrote; an admin's later edit is kept and reported.
 *  - One transaction per registered record group; rows go through the query
 *    builder, so model events (and append-only guards meant for REAL
 *    ledgers) are bypassed only for demo rows reached from demo roots.
 */
class DemoDataPurger
{
    /** Tables whose rows are only ever deleted when they are demo data. */
    protected const PROTECTED = ['orders', 'users', 'drivers', 'stores', 'branches', 'cities', 'delivery_areas',
        'store_categories', 'admins', 'currencies', 'payment_methods', 'roles', 'permissions', 'settings', 'categories',
        'products', 'plus_plans'];

    /** @var array<string, list<array{table: string, column: string, on_delete: string}>> */
    protected array $children = [];

    /** @var array<string, bool> */
    protected array $hasId = [];

    /** @var array<string, array<int, true>> demo ids per protected table (registered or recognised) */
    protected array $allowed = [];

    /** @var array<string, int> rows deleted per table */
    public array $deleted = [];

    /** @var list<string> */
    public array $kept = [];

    /** @var list<string> */
    public array $notes = [];

    public function purge(): void
    {
        $this->loadSchema();
        $this->loadAllowed();

        $created = DemoRecord::query()->where('action', DemoRecord::ACTION_CREATED)->orderByDesc('id')->get();
        // Dependants first: orders before people, people before products…
        $rank = ['orders' => 0, 'plus_requests' => 1, 'plus_memberships' => 2, 'driver_cash_settlements' => 3, 'offers' => 4,
            'home_sliders' => 5, 'users' => 6, 'drivers' => 7, 'plus_store_discounts' => 8, 'plus_plans' => 9, 'products' => 10];
        $groups = $created->groupBy(fn (DemoRecord $r) => $this->table($r->model_type))
            ->sortBy(fn ($rows, $table) => $rank[$table] ?? 50);

        foreach ($groups as $table => $records) {
            foreach ($records->chunk(200) as $chunk) {
                $this->purgeRecords($table, $chunk->all());
            }
        }

        $this->restoreChanged();
        $this->polymorphicLeftovers();
    }

    /** @param list<DemoRecord> $records */
    protected function purgeRecords(string $table, array $records): void
    {
        try {
            DB::transaction(function () use ($table, $records) {
                $this->deleteRows($table, array_map(fn ($r) => (int) $r->model_id, $records));
                DemoRecord::query()->whereIn('id', array_map(fn ($r) => $r->id, $records))->delete();
            });
        } catch (DemoPurgeBlocked $blocked) {
            if (count($records) === 1) {
                $this->kept[] = "{$records[0]->demo_key}: kept — {$blocked->getMessage()}";

                return;
            }
            foreach ($records as $record) {
                $this->purgeRecords($table, [$record]);
            }
        }
    }

    /** @param list<int> $ids */
    protected function deleteRows(string $table, array $ids, int $depth = 0): void
    {
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return;
        }
        if ($depth > 12) {
            throw new RuntimeException("Demo purge: dependency chain too deep at {$table}.");
        }
        $this->guard($table, $ids);

        foreach ($this->children[$table] ?? [] as ['table' => $child, 'column' => $column, 'on_delete' => $onDelete]) {
            foreach (array_chunk($ids, 500) as $chunk) {
                if ($onDelete === 'set null') {
                    DB::table($child)->whereIn($column, $chunk)->update([$column => null]);

                    continue;
                }
                if (! $this->hasId[$child]) {
                    $this->count($child, DB::table($child)->whereIn($column, $chunk)->delete());

                    continue;
                }
                $childIds = DB::table($child)->whereIn($column, $chunk)->pluck('id')->map(fn ($id) => (int) $id)->all();
                if ($child === $table) {
                    // Self-reference inside the set (a demo category's demo
                    // sub-categories): unlink them first, then delete together.
                    DB::table($table)->whereIn('id', array_intersect($childIds, $ids))->update([$column => null]);
                    $childIds = array_diff($childIds, $ids);
                }
                $this->deleteRows($child, $childIds, $depth + 1);
            }
        }

        foreach (array_chunk($ids, 500) as $chunk) {
            $this->count($table, DB::table($table)->whereIn('id', $chunk)->delete());
        }
    }

    /** @param list<int> $ids */
    protected function guard(string $table, array $ids): void
    {
        if (! in_array($table, self::PROTECTED, true)) {
            return;
        }
        $real = array_values(array_filter($ids, fn ($id) => ! isset($this->allowed[$table][$id])));
        if ($real !== []) {
            throw new DemoPurgeBlocked("real {$table} #".implode(', #', array_slice($real, 0, 5)).' depend on it');
        }
    }

    protected function restoreChanged(): void
    {
        foreach (DemoRecord::query()->where('action', DemoRecord::ACTION_CHANGED)->get() as $record) {
            $table = $this->table($record->model_type);
            $row = DB::table($table)->where('id', $record->model_id)->first();
            if ($row !== null) {
                $restore = [];
                foreach ((array) ($record->original['before'] ?? []) as $column => $value) {
                    $after = $record->original['after'][$column] ?? null;
                    if ((string) ($row->{$column} ?? '') === (string) ($after ?? '')) {
                        $restore[$column] = $value;
                    } else {
                        $this->notes[] = "{$record->demo_key}: {$column} was changed after seeding; left as it is";
                    }
                }
                if ($restore !== []) {
                    DB::table($table)->where('id', $record->model_id)->update($restore);
                    $this->count("{$table} (restored)", 1);
                }
            }
            $record->delete();
        }
    }

    /** Tokens, notifications, device tokens and one-time codes of demo accounts (no foreign keys). */
    protected function polymorphicLeftovers(): void
    {
        $users = array_keys($this->allowed['users'] ?? []);
        $drivers = array_keys($this->allowed['drivers'] ?? []);
        $morphs = [[(new User)->getMorphClass(), $users], [(new Driver)->getMorphClass(), $drivers]];
        foreach (['notifications' => 'notifiable', 'personal_access_tokens' => 'tokenable', 'device_tokens' => 'tokenable',
            'otps' => 'verifiable', 'password_reset_grants' => 'verifiable'] as $table => $morph) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach ($morphs as [$type, $ids]) {
                foreach (array_chunk($ids, 500) as $chunk) {
                    $this->count($table, DB::table($table)->where("{$morph}_type", $type)->whereIn("{$morph}_id", $chunk)->delete());
                }
            }
        }
        if (Schema::hasTable('phone_otps')) {
            $this->count('phone_otps', DB::table('phone_otps')->where('phone', 'like', DemoData::PHONE_PREFIX.'%')->delete());
        }
    }

    protected function loadSchema(): void
    {
        $database = DB::connection()->getDriverName() === 'mysql' ? DB::connection()->getDatabaseName() : null;
        foreach (Schema::getTables() as $info) {
            if ($database !== null && isset($info['schema']) && $info['schema'] !== $database) {
                continue; // other databases on the same server
            }
            $table = $info['name'];
            $this->hasId[$table] = Schema::hasColumn($table, 'id');
            foreach (Schema::getForeignKeys($table) as $fk) {
                $parent = $fk['foreign_table'];
                $this->children[$parent][] = [
                    'table' => $table, 'column' => $fk['columns'][0],
                    'on_delete' => strtolower((string) ($fk['on_delete'] ?? '')),
                ];
            }
        }
    }

    /** Ids in protected tables that may be deleted: registered as created, or demo by convention. */
    protected function loadAllowed(): void
    {
        foreach (DemoRecord::query()->where('action', DemoRecord::ACTION_CREATED)->get(['model_type', 'model_id']) as $r) {
            $this->allowed[$this->table($r->model_type)][(int) $r->model_id] = true;
        }
        $mark = function (string $table, $query) {
            foreach ($query->pluck('id') as $id) {
                $this->allowed[$table][(int) $id] = true;
            }
        };
        $mark('orders', DB::table('orders')->where('order_number', 'like', DemoData::ORDER_PREFIX.'%'));
        $mark('users', DB::table('users')->where('email', 'like', '%@'.DemoData::EMAIL_DOMAIN));
        $mark('drivers', DB::table('drivers')->where('phone', 'like', DemoData::PHONE_PREFIX.'%'));
        // Only REGISTERED users and drivers are purge roots; the conventions
        // above only allow reaching them from demo orders.
    }

    protected function table(string $morphType): string
    {
        $class = Relation::getMorphedModel($morphType) ?? $morphType;

        return (new $class)->getTable();
    }

    protected function count(string $table, int $rows): void
    {
        if ($rows > 0) {
            $this->deleted[$table] = ($this->deleted[$table] ?? 0) + $rows;
        }
    }
}
