<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * WAFFRLI (2027-01-05) — a store's cover picture beside its logo, and its
 * place in the customers' lists.
 *
 * stores.image / image_thumb: new and empty; logos are not touched.
 *
 * stores.sort_order existed (NOT NULL, default 0) and had no effect for
 * customers since 2026-12-20. It decides again: 1 is first, NULL is "no place
 * chosen". The old default 0 meant exactly that, so 0 becomes NULL; a number
 * an administrator typed stays.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            $table->string('image')->nullable()->after('logo_thumb');
            $table->string('image_thumb')->nullable()->after('image');
            $table->unsignedInteger('sort_order')->nullable()->default(null)->change();
        });
        DB::table('stores')->where('sort_order', 0)->update(['sort_order' => null]);
    }

    public function down(): void
    {
        DB::table('stores')->whereNull('sort_order')->update(['sort_order' => 0]);
        Schema::table('stores', function (Blueprint $table) {
            $table->unsignedInteger('sort_order')->default(0)->nullable(false)->change();
            $table->dropColumn(['image', 'image_thumb']);
        });
    }
};
