<?php

namespace Tests\Feature\StoreApp;

use App\Enums\FulfilmentState;
use App\Enums\OrderStatus;
use App\Filament\Pages\OrderOperationsPage;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Filament\Widgets\OperationsOverview;
use App\Filament\Widgets\PendingOrdersTable;
use App\Models\Order;
use App\Services\Fulfilment\OperationsBoard;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/** WAFFRLI (2026-12-26, phase 6) — operations center, order page actions and review queues. */
class OrderOperationsPageTest extends StoreAppTestCase
{
    /** @return array<string, Order> one order per situation */
    private function situations(): array
    {
        $o = [];
        $o['expired'] = $this->approved();
        $this->travel(4)->minutes();
        $this->sweep();
        $o['review'] = $this->order($this->customer(), $this->branch, '12');
        $o['awaiting'] = $this->approved();
        $o['rejected'] = $this->approved();
        $this->app()->postJson("/api/v1/store/orders/{$o['rejected']->id}/reject", ['reason' => 'kitchen_overloaded'])->assertOk();
        $o['preparing'] = $this->preparing(60);
        $o['ready'] = $this->preparing(60);
        $this->app()->postJson("/api/v1/store/orders/{$o['ready']->id}/ready")->assertOk();
        $o['at_store'] = $this->preparing(60);
        $driver = $this->assign($o['at_store']);
        $this->driverApi($driver)->postJson("/api/v1/driver/orders/{$o['at_store']->id}/arrived-at-store")->assertOk();
        $o['road'] = $this->preparing(60);
        $driver = $this->assign($o['road']);
        $this->app()->postJson("/api/v1/store/orders/{$o['road']->id}/ready")->assertOk();
        $this->driverApi($driver)->postJson("/api/v1/driver/orders/{$o['road']->id}/pickup")->assertOk();

        return $o;
    }

    public function test_groups_show_each_order_where_it_belongs(): void
    {
        $o = $this->situations();
        $board = app(OperationsBoard::class);
        $expected = [
            'all' => array_keys($o),
            'review' => ['review'], 'intervention' => ['expired', 'rejected', 'ready'], 'awaiting_store' => ['awaiting'], 'deadline_expired' => ['expired'],
            'issues' => ['rejected'], 'preparing' => ['preparing', 'at_store'], 'needs_driver' => ['preparing', 'ready'], 'pending_offers' => [],
            'overdue' => [], 'ready_no_driver' => ['ready'], 'ready_waiting' => [], 'driver_at_store' => ['at_store'], 'on_the_road' => ['road'], 'ready_for_customer' => [],
        ];
        $this->assertSame(array_map('count', $expected), array_replace(array_flip(array_keys($expected)), $board->counts()));
        foreach ($expected as $group => $names) {
            $this->assertEqualsCanonicalizing(array_map(fn ($n) => $o[$n]->id, $names), $board->group($group)->pluck('orders.id')->all(), $group);
        }

        $page = Livewire::actingAs($this->admin, 'admin_web')->test(OrderOperationsPage::class)->assertCanSeeTableRecords($o);
        foreach (['intervention', 'on_the_road', 'review'] as $group) {
            $page->call('showGroup', $group)->assertCanSeeTableRecords(array_map(fn ($n) => $o[$n], $expected[$group]))->assertCountTableRecords(count($expected[$group]));
        }
        $page->call('showGroup', 'unknown')->assertSet('group', 'all');
        // Urgent problems first.
        $first = $page->instance()->getTableRecords()->first();
        $this->assertContains($first->id, [$o['expired']->id, $o['rejected']->id, $o['ready']->id]);
        $page->filterTable('state', ['preparing'])->assertCanSeeTableRecords([$o['preparing'], $o['at_store']])->assertCanNotSeeTableRecords([$o['ready']])->resetTableFilters();
        $page->filterTable('intervention', true)->assertCanSeeTableRecords([$o['expired']])->assertCanNotSeeTableRecords([$o['awaiting']])->resetTableFilters();
        $page->filterTable('store', $this->store->id)->assertCountTableRecords(count($o))->filterTable('branch', $this->branch->id)->assertCountTableRecords(count($o));
        $page->filterTable('driver', $o['road']->fresh()->driver_id)->assertCountTableRecords(1);
    }

    public function test_page_cost_does_not_grow_with_the_orders(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            Livewire::actingAs($this->admin, 'admin_web')->test(OrderOperationsPage::class)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $this->situations();
        $count();
        $few = $count();
        $this->situations();
        $this->assertSame($few, $count());
    }

    public function test_actions_work_from_the_operations_center(): void
    {
        $o = $this->situations();
        $page = Livewire::actingAs($this->admin, 'admin_web')->test(OrderOperationsPage::class);

        $page->callTableAction('accept', $o['review'])->assertHasNoTableActionErrors();
        $this->assertSame(FulfilmentState::AwaitingStore, $this->f($o['review'])->state);
        $this->assertSame(OrderStatus::Pending, $o['review']->fresh()->status);

        $page->assertTableActionVisible('confirmOnBehalf', $o['expired'])->callTableAction('confirmOnBehalf', $o['expired'], ['preparation_minutes' => 30])->assertHasNoTableActionErrors();
        $this->assertSame('admin_after_timeout', $this->f($o['expired'])->confirmation_method);

        $page->callTableAction('confirmOnBehalf', $o['rejected'], ['preparation_minutes' => 30])->assertHasTableActionErrors(['reason' => 'required'])->unmountTableAction();
        $page->callTableAction('resolveIssue', $o['rejected'], ['note' => 'They will start in ten minutes'])->assertHasNoTableActionErrors();
        $this->assertSame(FulfilmentState::AwaitingStore, $this->f($o['rejected'])->state);

        $driver = $this->driver($this->city);
        $page->callTableAction('assign', $o['ready'], ['driver_id' => $driver->id])->assertHasNoTableActionErrors();
        $this->assertSame($driver->id, $o['ready']->fresh()->driver_id);

        $revision = $this->f($o['preparing'])->revision;
        $page->callTableAction('changeEstimate', $o['preparing'], ['mode' => 'add', 'minutes' => 5, 'revision' => $revision - 1]);
        $this->assertSame(0, $this->f($o['preparing'])->estimate_changes, 'an outdated form changes nothing');
        $page->callTableAction('changeEstimate', $o['preparing'], ['mode' => 'add', 'minutes' => 5, 'revision' => $revision]);
        $this->assertSame(1, $this->f($o['preparing'])->estimate_changes);
        $page->callTableAction('markReady', $o['preparing'], ['reason' => 'Confirmed by phone'])->assertHasNoTableActionErrors();
        $this->assertSame('admin', $this->f($o['preparing'])->ready_by_type);

        $page->callTableAction('authorizePickup', $o['at_store'], ['reason' => 'The bag is ready'])->assertHasNoTableActionErrors();
        $this->assertNotNull($this->f($o['at_store'])->pickup_authorized_at);
        $page->callTableAction('cancel', $o['at_store'], ['reason_code' => 'other']);
        $this->assertSame(OrderStatus::Cancelled, $o['at_store']->fresh()->status);
    }

    public function test_actions_follow_the_permissions(): void
    {
        $o = $this->situations();
        Livewire::actingAs($this->employee(['orders.view']), 'admin_web')->test(OrderOperationsPage::class)
            ->assertTableActionHidden('accept', $o['review'])->assertTableActionHidden('confirmOnBehalf', $o['expired'])->assertTableActionHidden('assign', $o['ready'])
            ->assertTableActionHidden('markReady', $o['preparing'])->assertTableActionHidden('takeOver', $o['preparing'])->assertTableActionHidden('cancel', $o['preparing']);
        Livewire::actingAs($this->employee(['orders.view', 'fulfilment.manage']), 'admin_web')->test(OrderOperationsPage::class)
            ->assertTableActionVisible('confirmOnBehalf', $o['expired'])->assertTableActionHidden('confirmOnBehalf', $o['awaiting'])
            ->assertTableActionHidden('takeOver', $o['preparing'])->assertTableActionHidden('authorizePickup', $o['at_store']);
        $this->actingAsAdmin($this->employee(['catalog.manage']))->get(OrderOperationsPage::getUrl())->assertForbidden();
    }

    public function test_order_page_asks_a_manual_store_for_the_preparation_time(): void
    {
        $manual = $this->order($this->customer(), $this->branch($this->store(), $this->city), '12');
        $page = Livewire::actingAs($this->admin, 'admin_web')->test(ViewOrder::class, ['record' => $manual->id])->assertOk();
        $page->callAction('accept', ['preparation_minutes' => null])->assertHasActionErrors(['preparation_minutes' => 'required'])->unmountAction();
        $page->callAction('accept', ['preparation_minutes' => 500])->assertHasActionErrors()->unmountAction();
        $page->callAction('accept', ['preparation_minutes' => 25])->assertHasNoActionErrors();
        $this->assertSame([OrderStatus::Accepted, 25], [$manual->fresh()->status, $this->f($manual)->original_prep_minutes]);
        $page->assertSee(__('fulfilment.admin.panel_title'))->assertSee(__('fulfilment.methods.admin_manual'))->assertSee(__('fulfilment.events.confirmed'));
        $page->mountAction('dispatchAdvice')->assertMountedActionModalSee(__('fulfilment.advice_reasons.no_driver'));
    }

    public function test_approved_orders_leave_the_review_queues(): void
    {
        $review = $this->order($this->customer(), $this->branch, '12');
        $waiting = $this->approved();
        $this->assertSame('1', OrderResource::getNavigationBadge());
        $this->actingAsAdmin($this->admin);
        Livewire::test(PendingOrdersTable::class)->assertCanSeeTableRecords([$review])->assertCanNotSeeTableRecords([$waiting]);
        Livewire::test(ListOrders::class, ['activeTab' => 'pending'])->assertCanSeeTableRecords([$review])->assertCanNotSeeTableRecords([$waiting]);
        Livewire::test(ListOrders::class)->set('activeTab', 'with_store')->assertCanSeeTableRecords([$waiting])->assertCanNotSeeTableRecords([$review]);
        $items = collect(OperationsOverview::items())->keyBy('key');
        $this->assertSame([1, 0], [$items['pending_orders']['count'], $items['order_intervention']['count']]);
    }

    public function test_pages_render_in_arabic(): void
    {
        $o = $this->situations();
        app()->setLocale('ar');
        Livewire::actingAs($this->admin, 'admin_web')->test(OrderOperationsPage::class)->assertSee('عمليات الطلبات')->assertSee('تحتاج تدخلك الآن')->assertSee('لم يؤكد المتجر')->assertDontSee('fulfilment.');
        Livewire::test(ViewOrder::class, ['record' => $o['rejected']->id])->assertSee('ضغط كبير في المطبخ')->assertDontSee('fulfilment.');
    }
}
