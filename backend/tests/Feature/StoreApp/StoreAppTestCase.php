<?php

namespace Tests\Feature\StoreApp;

use App\Models\Admin;
use App\Models\Branch;
use App\Models\City;
use App\Models\Driver;
use App\Models\Order;
use App\Models\OrderFulfilment;
use App\Models\Store;
use App\Models\StoreAccount;
use App\Services\Fulfilment\FulfilmentMonitor;
use App\Services\Order\OrderAdminService;
use App\Services\Platform\PlatformSettingsService;
use App\Support\Broadcasting\RecordingBroadcaster;
use Illuminate\Support\Str;
use Tests\Feature\Admin\AdminPanelTestCase;
use Tests\Support\WaffrliFixtures;

/**
 * WAFFRLI (2026-12-26, phase 6) — one store with the application enabled at
 * its branch, a manager account, and helpers for the store API, approvals
 * and the deadline sweep. Synthetic data; push and SMS use fakes.
 */
abstract class StoreAppTestCase extends AdminPanelTestCase
{
    use WaffrliFixtures;

    protected const PASSWORD = 'store-test-password-1';

    protected Admin $admin;

    protected City $city;

    protected Store $store;

    protected Branch $branch;

    protected StoreAccount $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfMinute());
        $this->admin = $this->superAdmin();
        $this->city = $this->city();
        $this->store = $this->store();
        $this->branch = $this->branch($this->store, $this->city);
        $this->enableApp($this->branch);
        $this->manager = $this->account($this->store);
    }

    protected function enableApp(Branch $branch): void
    {
        $branch->store->forceFill(['store_app_enabled' => true])->save();
        $branch->forceFill(['store_app_enabled' => true])->save();
    }

    /** @param list<Branch> $branches empty = all branches */
    protected function account(Store $store, string $role = 'manager', array $branches = [], array $attributes = []): StoreAccount
    {
        $account = new StoreAccount;
        $account->forceFill($attributes + [
            'store_id' => $store->id, 'username' => 'user-'.Str::lower(Str::random(8)), 'name' => 'Store user', 'role' => $role, 'language' => 'en',
            'password' => self::PASSWORD, 'must_change_password' => false, 'all_branches' => $branches === [], 'is_active' => true,
        ])->save();
        $account->branches()->sync(collect($branches)->pluck('id')->all());

        return $account->fresh();
    }

    protected function loginStore(StoreAccount $account, ?string $deviceId = null): string
    {
        return $this->postJson('/api/v1/store/login', array_filter(['username' => $account->username, 'password' => self::PASSWORD, 'device_name' => 'Test tablet', 'device_id' => $deviceId]))
            ->assertOk()->json('data.token');
    }

    protected function api(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json']);
    }

    /** The store app of the given account (a fresh token each time; the login limit is not under test here). */
    protected function app(?StoreAccount $account = null): static
    {
        $account ??= $this->manager;

        return $this->api($account->createToken('test', ['store'])->plainTextToken);
    }

    protected function driverApi(Driver $driver): static
    {
        return $this->api($driver->createToken('test', ['driver', '*'])->plainTextToken);
    }

    protected function orders(): OrderAdminService
    {
        return app(OrderAdminService::class);
    }

    /** A new order, approved by an administrator (application branch: waiting for the store). */
    protected function approved(?Branch $branch = null, string $total = '12', ?int $minutes = null): Order
    {
        return $this->orders()->accept($this->order($this->customer(), $branch ?? $this->branch, $total), $this->admin, $minutes)->fresh();
    }

    /** Approved and confirmed by the store with $minutes of preparation. */
    protected function preparing(int $minutes = 20, ?Branch $branch = null, ?StoreAccount $account = null): Order
    {
        $order = $this->approved($branch);
        $this->app($account)->postJson("/api/v1/store/orders/{$order->id}/confirm", ['preparation_minutes' => $minutes])->assertOk();

        return $order->fresh();
    }

    protected function assign(Order $order, ?Driver $driver = null): Driver
    {
        $driver ??= $this->driver($this->city);
        $this->orders()->assignDriver($order->fresh(), $driver, $this->admin);

        return $driver;
    }

    protected function f(Order $order): OrderFulfilment
    {
        return OrderFulfilment::query()->where('order_id', $order->id)->firstOrFail();
    }

    /** @param array<string, mixed> $values platform settings, saved like the dashboard does */
    protected function settings(array $values): void
    {
        app(PlatformSettingsService::class)->save($values, $this->admin);
    }

    protected function sweep(): array
    {
        return app(FulfilmentMonitor::class)->sweep();
    }

    /** @return list<string> types of the stored notifications, oldest first */
    protected function told(StoreAccount|Driver $who): array
    {
        return $who->notifications()->reorder()->orderBy('created_at')->get()->pluck('type')->values()->all();
    }

    /** @return list<string> open operational alerts of the order */
    protected function alerts(Order $order): array
    {
        return $order->operationalAlerts()->whereNull('resolved_at')->orderBy('type')->pluck('type')->all();
    }

    /** @return list<array<string, mixed>> live events on the account's channel */
    protected function live(StoreAccount $account): array
    {
        return array_column(RecordingBroadcaster::on("private-store-account.{$account->id}", 'store.order_changed'), 'payload');
    }
}
