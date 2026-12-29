<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WAFFRLI (2026-12-29) — one signed-in device per driver (DriverSessionService).
 * Additive: no existing row is touched, and a driver without a row here keeps
 * signing in as before.
 *
 * driver_sessions: which installation of the app holds the driver's token.
 * `active_driver_id` is the driver while the session is active and NULL once
 * it ended, so the unique index allows one active session per driver. The
 * token hash of an ended session lets the API tell that device why.
 * driver_session_takeovers: the short-lived, single-use question "sign out the
 * other device?", one per driver.
 *
 * No secret is stored: installation ids and tokens are SHA-256 hashes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('driver_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('driver_id')->constrained('drivers', 'id', 'fk_driver_sessions_driver')->cascadeOnDelete();
            $table->unsignedBigInteger('active_driver_id')->nullable();
            $table->unsignedBigInteger('access_token_id');
            $table->char('token_hash', 64);
            $table->char('installation_hash', 64)->nullable();
            $table->string('channel_key', 40)->nullable();
            $table->string('device_name', 100)->nullable();
            $table->timestamp('started_at');
            $table->timestamp('ended_at')->nullable();
            $table->string('end_reason', 20)->nullable();
            $table->timestamps();
            $table->unique('active_driver_id', 'driver_sessions_one_active');
            $table->index('token_hash', 'driver_sessions_token_idx');
        });

        Schema::create('driver_session_takeovers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('driver_id')->constrained('drivers', 'id', 'fk_driver_takeovers_driver')->cascadeOnDelete();
            $table->char('challenge_hash', 64);
            $table->char('installation_hash', 64);
            $table->char('credential_hash', 64);
            $table->json('access_token_ids');
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->unique('challenge_hash', 'driver_takeovers_challenge_unique');
            $table->index(['driver_id', 'installation_hash'], 'driver_takeovers_device_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('driver_session_takeovers');
        Schema::dropIfExists('driver_sessions');
    }
};
