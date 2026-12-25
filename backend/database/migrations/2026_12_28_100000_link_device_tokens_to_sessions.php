<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WAFFRLI (stale sessions) — the sign-in session that registered a push
 * token. Null for tokens registered before this column existed; the next
 * registration fills it. Deliberately no foreign key: a token whose session
 * is gone must keep pointing to it, so that it is recognised and never
 * pushed to (ON DELETE SET NULL would make it look like an old token).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('device_tokens', function (Blueprint $table) {
            $table->unsignedBigInteger('access_token_id')->nullable()->after('device_id');
            $table->index('access_token_id', 'device_tokens_session_idx');
        });
    }

    public function down(): void
    {
        Schema::table('device_tokens', function (Blueprint $table) {
            $table->dropIndex('device_tokens_session_idx');
            $table->dropColumn('access_token_id');
        });
    }
};
