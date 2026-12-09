<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** One-time reset: existing test accounts must respect normal branch hours. */
return new class extends Migration
{
    public function up(): void
    {
        // Missing key already defaults to false. Reset a previously saved override.
        DB::table('settings')->where('key', 'testing.bypass_branch_availability')
            ->update(['value' => json_encode(false), 'updated_at' => now()]);
    }

    public function down(): void
    {
        // Do not re-enable a bypass of branch availability during rollback.
    }
};
