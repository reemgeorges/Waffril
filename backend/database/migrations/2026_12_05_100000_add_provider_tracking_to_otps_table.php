<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WAFFRLI (2026-12-05) — provider tracking for OTP sends (LightOTP).
 *
 * Additive only: four NULLABLE columns, no data change, no index rebuild of
 * existing columns. Safe on a live table.
 *  - delivery_provider:        lightotp | twilio | fake ...
 *  - provider_message_id:      the provider's message id (for support/tracking)
 *  - provider_status:          the status the provider ANSWERED with (e.g.
 *                              Pending/Sent). Acceptance, not delivery.
 *  - delivery_idempotency_key: UUID sent with the request; every retry of the
 *                              same send reuses it (no double billing).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('otps', function (Blueprint $table) {
            if (! Schema::hasColumn('otps', 'delivery_provider')) {
                $table->string('delivery_provider', 32)->nullable();
            }
            if (! Schema::hasColumn('otps', 'provider_message_id')) {
                $table->string('provider_message_id', 100)->nullable()->index();
            }
            if (! Schema::hasColumn('otps', 'provider_status')) {
                $table->string('provider_status', 32)->nullable();
            }
            if (! Schema::hasColumn('otps', 'delivery_idempotency_key')) {
                $table->uuid('delivery_idempotency_key')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('otps', function (Blueprint $table) {
            if (Schema::hasColumn('otps', 'provider_message_id')) {
                $table->dropIndex(['provider_message_id']);
            }
            foreach (['delivery_provider', 'provider_message_id', 'provider_status', 'delivery_idempotency_key'] as $column) {
                if (Schema::hasColumn('otps', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
