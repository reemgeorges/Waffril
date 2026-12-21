<?php

use App\Support\Auth\AdminPermissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * WAFFRLI (2026-12-20) — registers the permissions added on 2026-12-20 so
 * roles can be granted them without re-running AdminAccessSeeder. Additive
 * and idempotent (findOrCreate); no role is changed — the super-admin is
 * unrestricted anyway. down() leaves them (removing permissions would
 * silently strip roles).
 */
return new class extends Migration
{
    public const PERMISSIONS = ['customers.block_ordering', 'trips.view', 'trips.manage', 'trips.settle'];

    public function up(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }
        foreach (self::PERMISSIONS as $name) {
            if (in_array($name, AdminPermissions::all(), true)) {
                Permission::findOrCreate($name, AdminPermissions::GUARD);
            }
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void {}
};
