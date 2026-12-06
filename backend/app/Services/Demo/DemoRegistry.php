<?php

namespace App\Services\Demo;

use App\Models\DemoRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * WAFFRLI (2026-12-06) — the demo_records registry: what the demo seeder
 * created next to real data, and which real values it changed (with the
 * original kept), under deterministic keys so re-runs find them.
 */
class DemoRegistry
{
    /** @var array<string, DemoRecord>|null */
    protected ?array $cache = null;

    /** The registered record for $key, or null. */
    public function find(string $key): ?DemoRecord
    {
        $this->cache ??= DemoRecord::query()->get()->keyBy('demo_key')->all();

        return $this->cache[$key] ?? null;
    }

    /** The model registered under $key (null when missing or deleted meanwhile). */
    public function model(string $key): ?Model
    {
        $record = $this->find($key);
        if ($record === null) {
            return null;
        }
        $class = Relation::getMorphedModel($record->model_type) ?? $record->model_type;

        return $class::query()->find($record->model_id);
    }

    /** Returns the model registered under $key, or creates it with $create and registers it. */
    public function created(string $key, callable $create): Model
    {
        if ($existing = $this->model($key)) {
            return $existing;
        }
        $model = $create();
        $this->register($key, $model, DemoRecord::ACTION_CREATED);

        return $model;
    }

    /**
     * Changes real columns of $model, keeping the original values for the
     * purge. A value already changed under $key is not changed again (an
     * admin's later edit wins over a re-run).
     */
    public function change(string $key, Model $model, array $values): void
    {
        if ($this->find($key) !== null) {
            return;
        }
        $before = [];
        foreach (array_keys($values) as $column) {
            $before[$column] = $model->getRawOriginal($column);
        }
        $model->forceFill($values)->save();
        $after = [];
        foreach (array_keys($values) as $column) {
            $after[$column] = $model->getRawOriginal($column);
        }
        // "after" lets the purge restore only values nobody changed since.
        $this->register($key, $model, DemoRecord::ACTION_CHANGED, ['before' => $before, 'after' => $after]);
    }

    public function register(string $key, Model $model, string $action, ?array $original = null): DemoRecord
    {
        $record = DemoRecord::query()->updateOrCreate(['demo_key' => $key], [
            'model_type' => $model->getMorphClass(), 'model_id' => $model->getKey(),
            'action' => $action, 'original' => $original,
        ]);
        if ($this->cache !== null) {
            $this->cache[$key] = $record;
        }

        return $record;
    }

    public function forget(): void
    {
        $this->cache = null;
    }
}
