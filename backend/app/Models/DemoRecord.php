<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * WAFFRLI (2026-12-06) — one demo record added next to real data, or one real
 * value the demo seeder changed (original kept). See App\Support\Demo\DemoData.
 *
 * @property string $demo_key
 * @property string $model_type
 * @property int $model_id
 * @property string $action
 * @property array|null $original
 */
class DemoRecord extends Model
{
    public const ACTION_CREATED = 'created';

    public const ACTION_CHANGED = 'changed';

    protected $fillable = ['demo_key', 'model_type', 'model_id', 'action', 'original'];

    protected $casts = ['original' => 'array', 'model_id' => 'integer'];
}
