<?php

namespace Tests\Feature\Customer;

use App\Enums\OrderStatus;
use App\Filament\Pages\FulfilmentReportPage;
use App\Filament\Pages\OrderOperationsPage;
use App\Filament\Resources\Branches\Pages\EditBranch;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Filament\Resources\StoreSettlements\Pages\ListStoreSettlements;
use App\Filament\Widgets\FinanceOverview;
use App\Filament\Widgets\OperationsOverview;
use App\Filament\Widgets\TodayOverview;
use App\Models\Order;
use App\Models\OrderPickup;
use App\Models\StoreSettlement;
use App\Models\StoreSettlementEntry;
use App\Services\Fulfilment\FulfilmentReport;
use App\Services\Order\StoreSettlementService;
use Filament\Facades\Filament;
use Livewire\Livewire;

/** WAFFRLI (2027-01-02) — self-pickup in the dashboard: settings, order page, handover, restaurant accounts, reports. */
class PickupDashboardTest extends PickupTestCase
{
    private function dashboard(string $locale = 'ar'): void
    {
        $this->app['auth']->forgetGuards();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->admin, 'admin_web');
        app()->setLocale($locale);
    }

    public function test_an_administrator_turns_pickup_on_for_a_branch(): void
    {
        $this->branch->forceFill(['pickup_enabled' => false])->save();
        $this->dashboard();
        $page = fn () => Livewire::test(EditBranch::class, ['record' => $this->branch->getRouteKey()]);
        $page()->assertSee('يوفر الاستلام من المطعم')->fillForm(['delivery_enabled' => false, 'pickup_enabled' => false])->call('save')->assertHasFormErrors(['delivery_enabled']);
        $page()->fillForm(['delivery_enabled' => true, 'pickup_enabled' => true])->call('save')->assertHasNoFormErrors();
        $this->assertTrue($this->branch->fresh()->pickup_enabled);
    }

    public function test_the_order_screens_show_pickup_and_hide_everything_about_drivers(): void
    {
        $order = $this->ready();
        $delivery = Order::query()->findOrFail($this->checkout($this->cart()['id'])->assertOk()->json('data.order.id'));
        $this->dashboard();
        Livewire::test(ListOrders::class)->filterTable('fulfillment_method', 'pickup')->assertCanSeeTableRecords([$order])->assertCanNotSeeTableRecords([$delivery]);
        $page = Livewire::test(ViewOrder::class, ['record' => $order->id])
            ->assertSee($this->branch->name)->assertSee('المطلوب من الزبون عند الاستلام')->assertSee('نقدًا في المطعم')->assertSee('جاهز للاستلام من المطعم')
            ->assertDontSee($this->code($order))
            ->assertActionVisible('handOver')->assertActionHidden('assign')->assertActionHidden('sendOffer')->assertActionHidden('forceAssign')->assertActionHidden('dispatchAdvice')->assertActionHidden('driverMovement');
        Livewire::test(ViewOrder::class, ['record' => $delivery->id])->assertActionHidden('handOver')->assertDontSee('المطلوب من الزبون عند الاستلام');
        Livewire::test(OrderOperationsPage::class, ['group' => 'ready_for_customer'])->assertCanSeeTableRecords([$order])->assertSee('دون سائق');
        $this->assertNotContains($order->id, Livewire::test(ListOrders::class, ['activeTab' => 'needs_driver'])->instance()->getTableRecords()->pluck('id')->all());
        Livewire::test(OperationsOverview::class)->assertOk();

        $page->callAction('handOver', ['code' => $this->wrong($order), 'cash_received' => true]);
        $this->assertSame([OrderStatus::Accepted, 1], [$order->fresh()->status, OrderPickup::query()->where('order_id', $order->id)->value('failed_attempts')]);
        $page->callAction('handOver', ['code' => $this->code($order), 'cash_received' => false])->assertHasActionErrors(['cash_received']);
        Livewire::test(ViewOrder::class, ['record' => $order->id])->callAction('handOver', ['code' => $this->code($order), 'cash_received' => true])->assertHasNoActionErrors();
        $this->assertSame(OrderStatus::Delivered, $order->fresh()->status);
        Livewire::test(ViewOrder::class, ['record' => $order->id])->assertSee('تم استلام الطلب')->assertSee('رمز الزبون')->assertSee($this->admin->name)->assertSee('للمنصة على المطعم');
    }

    public function test_the_exceptional_handover_asks_for_a_reason(): void
    {
        $order = $this->preparing();
        $this->dashboard('en');
        $page = Livewire::test(ViewOrder::class, ['record' => $order->id]);
        $page->callAction('handOver', ['cash_received' => true])->assertHasActionErrors(['reason']);
        Livewire::test(ViewOrder::class, ['record' => $order->id])->callAction('handOver', ['reason' => 'Customer has no phone', 'cash_received' => true])->assertHasNoActionErrors();
        $this->assertSame('override', OrderPickup::query()->where('order_id', $order->id)->value('verification'));
    }

    public function test_restaurant_accounts_are_shown_and_settled(): void
    {
        $order = $this->ready();
        $this->handover($order)->assertOk();
        $this->dashboard();
        $entry = StoreSettlementEntry::query()->sole();
        $key = $entry->store_id.':'.$entry->currency_id.':-1000.0000';
        $finance = collect(FinanceOverview::rows())->firstWhere('code', 'SYP');
        $this->assertSame(['0.0000', '1000.0000'], [$finance['to_restaurants'], $finance['from_restaurants']]);
        Livewire::test(FinanceOverview::class)->assertSee('مستحق على المطاعم');

        $page = Livewire::test(ListStoreSettlements::class)->assertCanSeeTableRecords([$entry])->assertSee('للمنصة على المطعم');
        $page->callAction('settle', ['account' => $key, 'reference' => 'REC-1'])->assertHasNoActionErrors();
        $this->assertSame(['-1000.0000', 'REC-1'], [(string) StoreSettlement::query()->sole()->amount, StoreSettlement::query()->sole()->reference]);
        $page = Livewire::test(ListStoreSettlements::class);
        $page->callAction('adjust', ['store_id' => $entry->store_id, 'order_number' => $order->order_number, 'direction' => 'to_restaurant', 'amount' => '20', 'note' => 'Agreed by phone'])->assertHasNoActionErrors();
        $this->assertSame('2000.0000', (string) app(StoreSettlementService::class)->balance($entry->store_id, $entry->currency_id)->toScale(4));
    }

    public function test_reports_keep_pickup_and_delivery_apart(): void
    {
        $order = $this->ready();
        $this->travel(12)->minutes();
        $this->handover($order)->assertOk();
        $this->dashboard('en');
        $period = ['from' => now()->subDay(), 'until' => now()->addDay()];
        $pickup = (new FulfilmentReport($period + ['method' => 'pickup']))->summary();
        $this->assertSame([1, 1, 720.0, 0, 0], [$pickup['orders'], $pickup['pickup_orders'], $pickup['durations']['customer_waiting']['seconds'], $pickup['durations']['ready_waiting']['orders'], $pickup['durations']['assignment']['orders']]);
        $this->assertSame(0, (new FulfilmentReport($period + ['method' => 'delivery']))->summary()['pickup_orders']);
        Livewire::test(FulfilmentReportPage::class)->set('data.method', 'pickup')->assertSee('Waiting for the customer')->assertSee('(1 pickup)');
        $today = TodayOverview::figures();
        $this->assertSame(1, $today['collected_at_restaurant']);
        Livewire::test(TodayOverview::class)->assertSee('1 of them collected at the restaurant');
    }
}
