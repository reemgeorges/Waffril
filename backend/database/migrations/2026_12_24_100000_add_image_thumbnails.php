<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WAFFRLI (2026-12-24, phase 5) — list-card thumbnails (~400 px WebP).
 * Nullable, additive; existing images get one only through the explicit
 * `waffrli:images-thumbnails --apply` maintenance command.
 */
return new class extends Migration
{
    /** table => [source column, thumb column] */
    private const COLUMNS = [
        'products' => ['image', 'image_thumb'],
        'store_packages' => ['image', 'image_thumb'],
        'stores' => ['logo', 'logo_thumb'],
        'categories' => ['image', 'image_thumb'],
        'store_categories' => ['image', 'image_thumb'],
    ];

    public function up(): void
    {
        foreach (self::COLUMNS as $table => [$source, $thumb]) {
            Schema::table($table, function (Blueprint $t) use ($source, $thumb) {
                $t->string($thumb)->nullable()->after($source);
            });
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $table => [, $thumb]) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn($thumb));
        }
    }
};
