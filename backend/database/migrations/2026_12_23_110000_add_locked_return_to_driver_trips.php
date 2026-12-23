<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WAFFRLI (2026-12-23) — the return-to-office distance is calculated and
 * LOCKED when the driver chooses "Return to office": road distance (OSRM)
 * from the driver's valid position at that moment to the office. What the
 * driver does afterwards never changes it. Additive columns only; trips
 * already completed or settled keep their stored values.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('driver_trips', function (Blueprint $table) {
            $table->decimal('return_origin_lat', 10, 7)->nullable()->after('return_started_at');
            $table->decimal('return_origin_lng', 10, 7)->nullable()->after('return_origin_lat');
            // device (fix sent with the request) | last_reported (driver's recent stored position)
            $table->string('return_origin_source', 16)->nullable()->after('return_origin_lng');
            $table->timestamp('return_origin_recorded_at')->nullable()->after('return_origin_source');
            $table->decimal('return_destination_lat', 10, 7)->nullable()->after('return_origin_recorded_at');
            $table->decimal('return_destination_lng', 10, 7)->nullable()->after('return_destination_lat');
            // locked | pending_routing (OSRM unavailable: retried from the same origin, never straight line)
            $table->string('return_lock_status', 24)->nullable()->after('return_destination_lng');
            $table->unsignedInteger('return_locked_distance_m')->nullable()->after('return_lock_status');
            $table->unsignedInteger('return_locked_duration_s')->nullable()->after('return_locked_distance_m');
            $table->string('return_lock_source', 16)->nullable()->after('return_locked_duration_s');
            $table->timestamp('return_locked_at')->nullable()->after('return_lock_source');
            $table->unsignedSmallInteger('return_lock_attempts')->default(0)->after('return_locked_at');
            // Reference only, never payable: straight-line distance origin → office.
            $table->unsignedInteger('return_straight_line_m')->nullable()->after('return_lock_attempts');
            // Locks voided because a new order resumed the trip (audit trail).
            $table->json('return_lock_history')->nullable()->after('return_straight_line_m');
        });
    }

    public function down(): void
    {
        Schema::table('driver_trips', function (Blueprint $table) {
            $table->dropColumn([
                'return_origin_lat', 'return_origin_lng', 'return_origin_source', 'return_origin_recorded_at',
                'return_destination_lat', 'return_destination_lng', 'return_lock_status', 'return_locked_distance_m',
                'return_locked_duration_s', 'return_lock_source', 'return_locked_at', 'return_lock_attempts',
                'return_straight_line_m', 'return_lock_history',
            ]);
        });
    }
};
