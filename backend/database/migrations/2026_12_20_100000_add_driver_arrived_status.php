<?php

use App\Support\Database\SchemaConstraints;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * WAFFRLI (2026-12-20) — order status `driver_arrived` (the driver is at the
 * customer's address; delivery not confirmed yet). Additive: a nullable
 * timestamp and wider CHECK lists on MySQL (existing rows already satisfy
 * them). down() narrows them back only when no row uses the new status.
 */
return new class extends Migration
{
    private const STATUSES_OLD = "'pending', 'accepted', 'assigned', 'picked_up', 'delivered', 'cancelled'";

    private const STATUSES_NEW = "'pending', 'accepted', 'assigned', 'picked_up', 'driver_arrived', 'delivered', 'cancelled'";

    public function up(): void
    {
        if (! Schema::hasColumn('orders', 'driver_arrived_at')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->timestamp('driver_arrived_at')->nullable()->after('picked_up_at');
            });
        }
        $this->checks(self::STATUSES_NEW, "'pending', 'accepted', 'assigned', 'picked_up', 'driver_arrived'", "from_status NOT IN ('picked_up', 'driver_arrived')");
    }

    public function down(): void
    {
        if (DB::table('orders')->where('status', 'driver_arrived')->exists()
            || DB::table('order_cancellations')->where('from_status', 'driver_arrived')->exists()) {
            throw new RuntimeException('Orders use the driver_arrived status; it cannot be removed.');
        }
        $this->checks(self::STATUSES_OLD, "'pending', 'accepted', 'assigned', 'picked_up'", "from_status <> 'picked_up'");
        if (Schema::hasColumn('orders', 'driver_arrived_at')) {
            Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('driver_arrived_at'));
        }
    }

    private function checks(string $statuses, string $cancellable, string $afterPickup): void
    {
        if (! SchemaConstraints::isMySql()) {
            return;
        }
        DB::statement('ALTER TABLE `orders` DROP CHECK `chk_orders_status`');
        SchemaConstraints::addCheck('orders', 'chk_orders_status', "status IN ({$statuses})");
        DB::statement('ALTER TABLE `order_cancellations` DROP CHECK `chk_oc_from_status`');
        SchemaConstraints::addCheck('order_cancellations', 'chk_oc_from_status', "from_status IN ({$cancellable})");
        DB::statement('ALTER TABLE `order_cancellations` DROP CHECK `chk_oc_after_pickup_handling`');
        SchemaConstraints::addCheck('order_cancellations', 'chk_oc_after_pickup_handling', "{$afterPickup} OR driver_handling <> 'not_applicable'");
    }
};
