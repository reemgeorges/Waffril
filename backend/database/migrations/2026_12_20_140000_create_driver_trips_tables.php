<?php

use App\Support\Database\SchemaConstraints;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WAFFRLI (2026-12-20) — driver trips. Additive: two new tables; nothing in
 * orders, payments, fees or history changes.
 *
 * A trip groups the orders a driver carries between leaving a start point
 * (the office or a recorded location) and either confirming arrival back
 * at the office or ending the trip without returning. Distances in meters:
 *  - actual_distance_m: validated GPS distance (DriverMovementService),
 *    counted once per segment however many orders share it;
 *  - return_actual_distance_m: the part of it driven while returning;
 *  - estimated_distance_m / return_estimated_distance_m: road estimates of
 *    the visited stop sequence (never presented as actual);
 *  - payable_distance_m: what the pay policy approves.
 * Amounts are exact decimals in stored units of the trip's pay currency;
 * the pay policy is snapshotted when the trip is finalized.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('driver_trips', function (Blueprint $table) {
            $table->id();
            $table->foreignId('driver_id')->constrained('drivers')->restrictOnDelete();
            // active → returning → completed (or cancelled when it never carried an order).
            $table->string('status', 16)->default('active');
            // office | recorded_location | unknown
            $table->string('start_source', 24);
            $table->decimal('start_lat', 10, 7)->nullable();
            $table->decimal('start_lng', 10, 7)->nullable();
            $table->timestamp('started_at');
            $table->string('office_name', 191)->nullable();
            $table->decimal('office_lat', 10, 7)->nullable();
            $table->decimal('office_lng', 10, 7)->nullable();
            // Return to office.
            $table->boolean('return_required')->default(false);
            $table->foreignId('return_requested_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamp('return_requested_at')->nullable();
            $table->timestamp('return_started_at')->nullable();
            $table->timestamp('returned_at')->nullable();
            $table->unsignedInteger('return_arrival_distance_m')->nullable();
            $table->foreignId('override_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->string('override_reason', 500)->nullable();
            // returned_to_office | ended_without_return | closed_by_admin | no_orders
            $table->string('completion', 32)->nullable();
            $table->decimal('end_lat', 10, 7)->nullable();
            $table->decimal('end_lng', 10, 7)->nullable();
            $table->timestamp('completed_at')->nullable();
            // Distances (meters).
            $table->unsignedInteger('actual_distance_m')->default(0);
            $table->unsignedInteger('return_actual_distance_m')->default(0);
            $table->unsignedInteger('estimated_distance_m')->nullable();
            $table->unsignedInteger('return_estimated_distance_m')->nullable();
            $table->string('estimate_source', 16)->nullable();
            $table->unsignedInteger('payable_distance_m')->nullable();
            $table->string('distance_basis', 16)->nullable();
            $table->unsignedInteger('gps_segments')->default(0);
            $table->json('stops')->nullable();
            $table->json('segments')->nullable();
            // Earnings and settlement.
            $table->foreignId('currency_id')->nullable()->constrained('currencies')->restrictOnDelete();
            $table->json('pay_policy')->nullable();
            $table->json('earnings_breakdown')->nullable();
            $table->decimal('earnings_amount', 18, 4)->nullable();
            $table->decimal('adjustment_amount', 18, 4)->default(0);
            $table->string('adjustment_reason', 500)->nullable();
            $table->decimal('total_amount', 18, 4)->nullable();
            // not_applicable | pending_review | approved | settled
            $table->string('settlement_status', 16)->default('not_applicable');
            $table->foreignId('approved_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('settled_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamp('settled_at')->nullable();
            $table->string('settlement_reference', 191)->nullable();
            $table->timestamps();

            $table->index(['driver_id', 'status'], 'idx_driver_trips_driver_status');
            $table->index(['status', 'started_at'], 'idx_driver_trips_status_started');
            $table->index(['settlement_status', 'completed_at'], 'idx_driver_trips_settlement');
        });

        Schema::create('driver_trip_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('driver_trip_id')->constrained('driver_trips')->cascadeOnDelete();
            $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $table->unsignedSmallInteger('sequence');
            $table->timestamp('attached_at');
            $table->timestamp('picked_up_at')->nullable();
            $table->timestamp('arrived_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('detached_at')->nullable();
            // null while open; delivered | cancelled | reassigned
            $table->string('outcome', 16)->nullable();
            $table->timestamps();

            $table->unique(['driver_trip_id', 'order_id'], 'uq_trip_order');
            $table->index(['order_id', 'detached_at'], 'idx_trip_orders_order');
        });

        SchemaConstraints::addCheck('driver_trips', 'chk_driver_trips_status', "status IN ('active','returning','completed','cancelled')");
        SchemaConstraints::addCheck('driver_trips', 'chk_driver_trips_settlement', "settlement_status IN ('not_applicable','pending_review','approved','settled')");
    }

    public function down(): void
    {
        Schema::dropIfExists('driver_trip_orders');
        Schema::dropIfExists('driver_trips');
    }
};
