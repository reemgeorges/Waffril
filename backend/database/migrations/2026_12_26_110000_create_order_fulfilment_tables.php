<?php

use App\Support\Database\SchemaConstraints;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WAFFRLI (2026-12-26, phase 6) — internal order fulfilment (store
 * confirmation, preparation, readiness, pickup at the store).
 *
 * orders.status stays the only public lifecycle. An order has at most one
 * fulfilment row, created when an administrator approves it. Orders approved
 * before this release have none and keep working exactly as before; nothing
 * is back-filled (no invented timestamps).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_fulfilments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->unique('uq_of_order')->constrained('orders', 'id', 'fk_of_order')->cascadeOnDelete();
            $table->foreignId('store_id')->constrained('stores', 'id', 'fk_of_store')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches', 'id', 'fk_of_branch')->restrictOnDelete();

            // Snapshot at approval; never rewritten by a later configuration change.
            $table->string('processing_mode', 8);
            $table->string('mode_reason', 32)->nullable();
            $table->string('state', 24);
            $table->unsignedInteger('revision')->default(1);
            // Deadlines and alert thresholds in force when the order entered the workflow.
            $table->json('policy');

            $table->timestamp('approved_at');
            $table->foreignId('approved_by_admin_id')->nullable()->constrained('admins', 'id', 'fk_of_approved_admin')->restrictOnDelete();

            // The current request; the first one and the store's first answer are kept for reports.
            $table->timestamp('requested_at')->nullable();
            $table->unsignedSmallInteger('request_count')->default(0);
            // Set once the store was notified; the sweep re-sends a request lost between commit and queue.
            $table->timestamp('request_notified_at')->nullable();
            $table->timestamp('first_requested_at')->nullable();
            $table->timestamp('first_response_at')->nullable();
            $table->timestamp('reminder_at')->nullable();
            $table->timestamp('confirmation_deadline_at')->nullable();
            $table->timestamp('reminded_at')->nullable();
            $table->timestamp('timed_out_at')->nullable();
            $table->unsignedSmallInteger('timeout_count')->default(0);

            $table->timestamp('confirmed_at')->nullable();
            $table->string('confirmed_by_type', 16)->nullable();
            $table->unsignedBigInteger('confirmed_by_id')->nullable();
            $table->string('confirmation_method', 24)->nullable();
            $table->boolean('admin_intervention')->default(false);

            // Explicit administrative takeover of an application order.
            $table->timestamp('taken_over_at')->nullable();
            $table->foreignId('taken_over_by_admin_id')->nullable()->constrained('admins', 'id', 'fk_of_takeover_admin')->restrictOnDelete();

            $table->unsignedSmallInteger('original_prep_minutes')->nullable();
            $table->timestamp('preparation_started_at')->nullable();
            $table->timestamp('original_ready_at')->nullable();
            $table->timestamp('current_ready_at')->nullable();
            $table->unsignedSmallInteger('estimate_changes')->default(0);
            $table->timestamp('overdue_notified_at')->nullable();

            $table->timestamp('ready_at')->nullable();
            $table->string('ready_by_type', 16)->nullable();
            $table->unsignedBigInteger('ready_by_id')->nullable();

            $table->timestamp('first_assigned_at')->nullable();
            // Pickup progress of the CURRENT driver (orders.driver_id is the assignment).
            $table->timestamp('store_en_route_at')->nullable();
            $table->timestamp('store_arrived_at')->nullable();

            $table->timestamp('pickup_authorized_at')->nullable();
            $table->foreignId('pickup_authorized_by_admin_id')->nullable()->constrained('admins', 'id', 'fk_of_pickup_admin')->restrictOnDelete();
            $table->timestamp('collected_at')->nullable();
            $table->boolean('collected_without_ready')->default(false);
            $table->timestamp('cancelled_at')->nullable();

            // Smart dispatch (road estimate of the best eligible driver); operational only, never money.
            $table->timestamp('recommended_dispatch_at')->nullable();
            $table->json('dispatch_estimate')->nullable();
            $table->timestamp('dispatch_estimated_at')->nullable();

            // The next moment the deadline sweep must look at this order (null = nothing pending).
            $table->timestamp('next_due_at')->nullable();
            $table->timestamps();

            $table->index('next_due_at', 'idx_of_next_due');
            $table->index(['branch_id', 'state', 'current_ready_at'], 'idx_of_branch_state');
            $table->index(['store_id', 'state'], 'idx_of_store_state');
            $table->index(['state', 'approved_at'], 'idx_of_state_approved');
            $table->index(['approved_at', 'store_id'], 'idx_of_approved');
        });
        SchemaConstraints::addCheck('order_fulfilments', 'chk_of_mode', "processing_mode IN ('app', 'manual')");
        SchemaConstraints::addCheck('order_fulfilments', 'chk_of_state', "state IN ('awaiting_store', 'issue', 'preparing', 'ready', 'collected', 'cancelled')");
        SchemaConstraints::addCheck('order_fulfilments', 'chk_of_confirmed', "state NOT IN ('preparing', 'ready') OR (confirmed_at IS NOT NULL AND current_ready_at IS NOT NULL AND original_ready_at IS NOT NULL)");
        SchemaConstraints::addCheck('order_fulfilments', 'chk_of_ready', "state <> 'ready' OR ready_at IS NOT NULL");

        // Append-only operational timeline.
        Schema::create('order_fulfilment_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders', 'id', 'fk_ofe_order')->cascadeOnDelete();
            $table->foreignId('store_id')->constrained('stores', 'id', 'fk_ofe_store')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches', 'id', 'fk_ofe_branch')->restrictOnDelete();
            $table->string('type', 40);
            $table->string('from_state', 24)->nullable();
            $table->string('to_state', 24)->nullable();
            $table->unsignedInteger('revision');
            $table->string('actor_type', 16);
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->unsignedBigInteger('driver_id')->nullable();
            $table->string('reason', 500)->nullable();
            $table->timestamp('previous_ready_at')->nullable();
            $table->timestamp('new_ready_at')->nullable();
            // Client-generated id of the request that caused the event (safe retries).
            $table->string('operation_id', 64)->nullable();
            $table->string('correlation_id', 64)->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('created_at');

            $table->unique(['order_id', 'operation_id'], 'uq_ofe_operation');
            $table->index(['order_id', 'id'], 'idx_ofe_order');
            $table->index(['type', 'created_at'], 'idx_ofe_type');
        });

        Schema::create('order_issues', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders', 'id', 'fk_oi_order')->cascadeOnDelete();
            $table->foreignId('store_id')->constrained('stores', 'id', 'fk_oi_store')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches', 'id', 'fk_oi_branch')->restrictOnDelete();
            // One unresolved report per order.
            $table->unsignedBigInteger('open_order_marker')->nullable()->unique('uq_oi_open');
            // rejection: before confirmation (blocks preparation); issue: after it.
            $table->string('kind', 16);
            $table->string('reason', 40);
            $table->string('note', 500)->nullable();
            $table->foreignId('order_item_id')->nullable()->constrained('order_items', 'id', 'fk_oi_item')->nullOnDelete();
            // Position in the item's package snapshot (null = the whole line).
            $table->unsignedSmallInteger('component_index')->nullable();
            $table->string('reported_by_type', 16);
            $table->unsignedBigInteger('reported_by_id')->nullable();
            $table->string('resolution', 24)->nullable();
            $table->string('resolution_note', 500)->nullable();
            $table->string('resolved_by_type', 16)->nullable();
            $table->unsignedBigInteger('resolved_by_id')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index('order_id', 'idx_oi_order');
            $table->index(['store_id', 'created_at'], 'idx_oi_store');
        });

        // Persistent operational alerts: open until the underlying condition ends (reading or
        // acknowledging one never resolves it).
        Schema::create('operational_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders', 'id', 'fk_oa_order')->cascadeOnDelete();
            $table->foreignId('store_id')->constrained('stores', 'id', 'fk_oa_store')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches', 'id', 'fk_oa_branch')->restrictOnDelete();
            $table->string('type', 40);
            $table->string('severity', 8);
            // "{type}:{order_id}" while open: at most one open alert per type and order.
            $table->string('open_key', 80)->nullable()->unique('uq_oa_open');
            $table->json('context')->nullable();
            $table->timestamp('opened_at');
            $table->timestamp('acknowledged_at')->nullable();
            $table->foreignId('acknowledged_by_admin_id')->nullable()->constrained('admins', 'id', 'fk_oa_ack_admin')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->string('resolution', 40)->nullable();
            $table->timestamps();

            $table->index(['resolved_at', 'severity'], 'idx_oa_unresolved');
            $table->index(['order_id', 'resolved_at'], 'idx_oa_order');
            $table->index(['type', 'opened_at'], 'idx_oa_type');
        });
    }

    /** Operational data only: orders, payments and histories are untouched. */
    public function down(): void
    {
        Schema::dropIfExists('operational_alerts');
        Schema::dropIfExists('order_issues');
        Schema::dropIfExists('order_fulfilment_events');
        Schema::dropIfExists('order_fulfilments');
    }
};
