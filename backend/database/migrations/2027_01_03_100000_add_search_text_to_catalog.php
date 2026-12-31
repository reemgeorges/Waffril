<?php

use App\Support\Search\SearchText;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * WAFFRLI (2026-12-31) — the normalized names the customer search compares.
 * Additive and nullable. Existing rows are filled once here; afterwards the
 * models write the column on save (HasSearchText). `updated_at` is untouched.
 *
 * No b-tree index: "contains" (LIKE '%…%') cannot use one.
 */
return new class extends Migration
{
    private const TABLES = ['stores', 'branches', 'products'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            if (! Schema::hasColumn($table, 'search_text')) {
                Schema::table($table, function (Blueprint $t) {
                    $column = $t->text('search_text')->nullable()->after('name');
                    if (DB::getDriverName() === 'mysql') {
                        // Compared as normalized; the same letters match on every database.
                        $column->collation('utf8mb4_bin');
                    }
                });
            }
            DB::table($table)->select(['id', 'name'])->whereNull('search_text')->chunkById(500, function ($rows) use ($table) {
                foreach ($rows as $row) {
                    $name = json_decode((string) $row->name, true);
                    $text = SearchText::of(is_array($name) ? $name : [(string) $row->name]);
                    if ($text !== null) {
                        DB::table($table)->where('id', $row->id)->update(['search_text' => $text]);
                    }
                }
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('search_text'));
        }
    }
};
