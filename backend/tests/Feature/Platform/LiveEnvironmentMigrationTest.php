<?php

namespace Tests\Feature\Platform;

use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Feature\Customer\CustomerTestCase;

/**
 * WAFFRLI (2026-12-13) — both live-only migrations on real data. They change
 * the schema, and MySQL commits a wrapping transaction on DDL, so these tests
 * run on a freshly migrated database without one; the next ordinary test
 * migrates again.
 */
class LiveEnvironmentMigrationTest extends CustomerTestCase
{
    public function refreshDatabase(): void
    {
        $this->artisan('migrate:fresh');
        $this->app[Kernel::class]->setArtisan(null);
        $this->beforeApplicationDestroyed(function () {
            RefreshDatabaseState::$migrated = false;
        });
    }

    /** Brings back the pre-contract schema and marks a customer as production may still have them. */
    protected function markAsFormerTestCustomer(User $user): void
    {
        $this->contractMigration()->down();
        DB::table('users')->where('id', $user->id)->update(['is_test_account' => true, 'test_authorized_at' => now()]);
        foreach (['testing.mode_enabled', 'testing.bypass_branch_availability'] as $key) {
            DB::table('settings')->updateOrInsert(['key' => $key], ['value' => json_encode(true), 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    protected function contractMigration(): object
    {
        return require database_path('migrations/2026_12_13_100000_drop_test_account_and_demo_registry.php');
    }

    public function test_stage_one_migration_only_switches_the_classification_off(): void
    {
        $former = $this->demoCustomer(3);
        $this->markAsFormerTestCustomer($former);
        $before = $this->snapshot();

        (require database_path('migrations/2026_12_12_100000_convert_test_accounts_to_live_customers.php'))->up();

        $this->assertSame(0, DB::table('users')->where('is_test_account', true)->count());
        $this->assertSame(0, DB::table('users')->whereNotNull('test_authorized_at')->count());
        $this->assertSame(0, DB::table('settings')->where('key', 'like', 'testing.%')->count());
        $after = $this->snapshot();
        unset($before['settings'], $after['settings']);
        $this->assertSame($before, $after, 'Every business row, id, relationship and balance is unchanged.');
        $this->assertSame($former->account_status, $former->fresh()->account_status);
    }

    public function test_stage_two_drops_only_the_retired_structures(): void
    {
        $former = $this->demoCustomer(3);
        $this->markAsFormerTestCustomer($former);
        DB::table('demo_records')->insert(['demo_key' => 'store:x', 'model_type' => 'store', 'model_id' => 1, 'action' => 'created', 'created_at' => now(), 'updated_at' => now()]);
        $permission = Permission::findOrCreate('testing.manage', 'admin');
        $role = Role::findOrCreate('former-testers', 'admin');
        $role->givePermissionTo($permission);
        (require database_path('migrations/2026_12_12_100000_convert_test_accounts_to_live_customers.php'))->up();
        $before = $this->snapshot();

        $this->contractMigration()->up();
        $this->contractMigration()->up(); // idempotent

        $this->assertFalse(Schema::hasColumn('users', 'is_test_account'));
        $this->assertFalse(Schema::hasColumn('users', 'test_authorized_at'));
        $this->assertFalse(Schema::hasColumn('users', 'test_authorized_by_admin_id'));
        $this->assertFalse(Schema::hasTable('demo_records'));
        $this->assertSame(0, DB::table('permissions')->where('name', 'testing.manage')->count());
        $this->assertTrue($role->fresh()->exists, 'The role itself is kept, only the retired grant goes.');
        $this->assertSame($before, $this->snapshot(), 'Every business row, id, relationship and balance is unchanged.');
        $this->assertSame($former->account_status, $former->fresh()->account_status);
    }

    /** @return array<string, mixed> */
    protected function snapshot(): array
    {
        $ids = fn (string $table) => DB::table($table)->orderBy('id')->pluck('id')->all();

        return [
            'users' => $ids('users'), 'orders' => $ids('orders'), 'order_items' => $ids('order_items'),
            'order_payments' => DB::table('order_payments')->orderBy('id')->get(['id', 'order_id', 'amount', 'collected_amount', 'status'])->map(fn ($r) => (array) $r)->all(),
            'wallets' => DB::table('wallets')->orderBy('id')->get(['id', 'user_id', 'currency_id', 'balance'])->map(fn ($r) => (array) $r)->all(),
            'wallet_transactions' => $ids('wallet_transactions'),
            'plus_memberships' => $ids('plus_memberships'), 'plus_cycles' => $ids('plus_cycles'),
            'stores' => $ids('stores'), 'branches' => $ids('branches'), 'products' => $ids('products'), 'drivers' => $ids('drivers'),
            'cities' => $ids('cities'), 'offers' => $ids('offers'),
            'order_numbers' => DB::table('orders')->orderBy('id')->pluck('order_number')->all(),
            'statuses' => DB::table('users')->orderBy('id')->pluck('account_status')->all(),
            'settings' => $ids('settings'),
        ];
    }
}
