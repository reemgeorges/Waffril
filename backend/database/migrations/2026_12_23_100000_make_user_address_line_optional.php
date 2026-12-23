<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * WAFFRLI (2026-12-23) — the "area and street" text of a customer address
 * (user_addresses.address_line, «المنطقة والشارع») becomes optional: the map
 * pin (lat/lng, required, CHECK-constrained) stays the delivery location.
 * Relaxing NOT NULL only: existing rows keep their values; nothing is
 * rewritten. down() refuses while any address has no line.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_addresses', function (Blueprint $table) {
            $table->string('address_line', 255)->nullable()->change();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('user_addresses') && DB::table('user_addresses')->whereNull('address_line')->exists()) {
            throw new RuntimeException('Some addresses have no address_line; refusing to make it required again.');
        }
        Schema::table('user_addresses', function (Blueprint $table) {
            $table->string('address_line', 255)->nullable(false)->change();
        });
    }
};
