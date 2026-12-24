<?php

use App\Support\Auth\AdminPermissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * WAFFRLI (2026-12-26, phase 6) — registers the Store Application
 * permissions. Additive and idempotent; no role is changed (the super-admin
 * is unrestricted; other roles are granted them explicitly in the panel).
 */
return new class extends Migration
{
    public const PERMISSIONS = ['store_app.manage', 'fulfilment.manage', 'fulfilment.override', 'fulfilment.reports'];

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
