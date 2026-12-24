<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WAFFRLI phase 6 — the movement tracker's working state (last reading, last accepted position).
 * Additive and nullable: a row without it continues from its stored reading. No distance, trip or
 * payment recorded earlier is touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('driver_movement_states', fn (Blueprint $table) => $table->json('track')->nullable());
    }

    public function down(): void
    {
        Schema::table('driver_movement_states', fn (Blueprint $table) => $table->dropColumn('track'));
    }
};
