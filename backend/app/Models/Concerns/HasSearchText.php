<?php

namespace App\Models\Concerns;

use App\Support\Search\SearchText;

/**
 * WAFFRLI (2026-12-31) — keeps `search_text` equal to the normalized name in
 * every language. Written on save only; never part of an API answer.
 */
trait HasSearchText
{
    public static function bootHasSearchText(): void
    {
        static::saving(function ($model) {
            if (! $model->exists || $model->isDirty('name')) {
                $model->setAttribute('search_text', SearchText::of($model->getTranslations('name')));
            }
        });
    }

    public function initializeHasSearchText(): void
    {
        $this->makeHidden('search_text');
    }
}
