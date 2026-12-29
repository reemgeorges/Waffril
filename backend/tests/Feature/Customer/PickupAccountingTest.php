<?php

namespace Tests\Feature\Customer;

use App\Exceptions\BusinessRuleException;
use App\Models\Admin;
use App\Models\DriverCashSettlement;
use App\Models\Offer;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\OrderRestaurantPayment;
use App\Models\PlusCycle;
use App\Models\PlusMembership;
use App\Models\PlusPlan;
use App\Models\PlusRequest;
use App\Models\PlusStoreDiscount;
use App\Models\StorePackage;
use App\Models\StoreSettlement;
use App\Models\StoreSettlementEntry;
use App\Services\Fulfilment\FulfilmentService;
use App\Services\Order\OrderAdminService;
use App\Services\Order\RefundService;
use App\Services\Order\StoreSettlementService;
use App\Services\Plus\PlusService;
use App\Services\Plus\StorePlusDiscounts;

/**
 * WAFFRLI (2027-01-02) — who owes whom after a self-pickup order. Every
 * example is merchandise of 100 new SYP (10 000 stored) at a restaurant that
 * gives the platform 10 %: its payable is 90.
 */
class PickupAccountingTest extends PickupTestCase
{
    /** The entry written at the handover: [restaurant payable, cash the restaurant took, platform owes (+) / restaurant owes (−)]. */
    private function sale(Order $order): array
    {
        $entry = StoreSettlementEntry::query()->where('order_id', $order->id)->sole();
        $this->assertSame((string) $order->fresh()->restaurant_payable_amount, (string) $entry->restaurant_payable);

        return [(string) $entry->restaurant_payable, (string) $entry->customer_cash, (string) $entry->amount];
    }

    private function collected(Order $order): Order
    {
        $this->handover($this->ready($order))->assertOk();
        $order = $order->fresh();
        // Whatever the payment, a pickup order leaves no trace in any driver account.
        $this->assertSame([0, 0, 0], [
            OrderRestaurantPayment::query()->where('order_id', $order->id)->count(),
            OrderPayment::query()->where('order_id', $order->id)->where(fn ($q) => $q->whereNotNull('collected_by_driver_id')->orWhereNotNull('driver_cash_settlement_id'))->count(),
            DriverCashSettlement::query()->whereHas('payments', fn ($q) => $q->where('order_id', $order->id))->count(),
        ]);
        $this->assertSame([null, '0.0000'], [$order->driver_id, (string) $order->delivery_fee]);
        $this->assertSame((string) $order->total, (string) OrderPayment::query()->where('order_id', $order->id)->sum('collected_amount').(str_contains((string) OrderPayment::query()->where('order_id', $order->id)->sum('collected_amount'), '.') ? '' : '.0000'));

        return $order;
    }

    /** Real wallet money: the refund of an earlier collected pickup order. */
    private function fundWallet(): Order
    {
        $order = $this->collected($this->placed());
        $payment = OrderPayment::query()->where('order_id', $order->id)->sole();
        app(RefundService::class)->refund($payment, (string) $payment->amount, 'other', 'test', $this->admin, 'fund-'.$order->id);

        return $order;
    }

    public function test_cash_the_restaurant_keeps_its_share_and_owes_the_rest(): void
    {
        $order = $this->collected($this->placed());
        $this->assertSame(['9000.0000', '10000.0000', '-1000.0000'], $this->sale($order));
        $payment = OrderPayment::query()->where('order_id', $order->id)->sole();
        $this->assertSame([OrderPayment::STATUS_PAID, $this->branch->id], [$payment->status, (int) $payment->collected_by_branch_id]);
    }

    public function test_wallet_and_mixed_payments_and_refunds(): void
    {
        $first = $this->fundWallet();
        // The refund is the platform's wallet credit; the restaurant's entry is unchanged, as with deliveries.
        $this->assertSame('-1000.0000', $this->sale($first)[2]);

        // Mixed: 40 from the wallet, 60 in cash at the counter.
        $mixed = $this->placed(['wallet_amount' => '40']);
        $shown = $this->shown($mixed)['pickup']['payment'];
        $this->assertSame(['mixed', '60.00'], [$shown['method'], $shown['amount_due']]);
        $this->collected($mixed);
        $this->assertSame(['9000.0000', '6000.0000', '3000.0000'], $this->sale($mixed));

        // Wallet only: nothing may be collected at the restaurant, and no cash confirmation is asked.
        $wallet = $this->placed(['wallet_amount' => 'max'], $this->cart($this->product('5000')));
        $wallet = $this->ready($wallet);
        $counter = $this->store()->getJson("/api/v1/store/orders/{$wallet->id}")->json('data.order.customer_pickup.payment');
        $this->assertSame(['wallet', '0.00', false], [$counter['method'], $counter['amount_due'], $counter['collect_cash']]);
        $this->handover($wallet, ['cash_received' => false])->assertOk();
        $this->assertSame(['4500.0000', '0.0000', '4500.0000'], $this->sale($wallet));
    }

    public function test_a_cancelled_order_returns_the_wallet_and_owes_the_restaurant_nothing(): void
    {
        $this->fundWallet();
        $entries = StoreSettlementEntry::query()->count();
        $order = $this->ready($this->placed(['wallet_amount' => 'max']));
        app(OrderAdminService::class)->cancelByAdmin($order, $this->admin, ['reason_code' => 'customer_unreachable']);
        $payment = OrderPayment::query()->where('order_id', $order->id)->sole();
        $this->assertSame((string) $payment->amount, (string) $payment->reversed_amount);
        $this->assertSame($entries, StoreSettlementEntry::query()->count());

        // The kitchen's loss, when agreed, is an explicit audited adjustment.
        $service = app(StoreSettlementService::class);
        $entry = $service->adjust($this->branch->store, $order->currency_id, '2000', 'Agreed for a prepared order nobody collected', $this->admin, 'adj-1', $order);
        $this->assertTrue($entry->is($service->adjust($this->branch->store, $order->currency_id, '2000', 'Agreed for a prepared order nobody collected', $this->admin, 'adj-1', $order)));
        $this->assertSame('1000.0000', (string) $service->balance($this->branch->store_id, $order->currency_id)->toScale(4), '−1000 of the first order + 2000');
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'store_settlement.adjusted', 'admin_id' => $this->admin->id]);
    }

    public function test_plus_keeps_its_merchandise_discount_and_no_free_delivery_is_used(): void
    {
        $plan = PlusPlan::query()->where('code', PlusPlan::DEFAULT_CODE)->first() ?? PlusPlan::create(['code' => PlusPlan::DEFAULT_CODE, 'name' => ['ar' => 'بلس', 'en' => 'PLUS'], 'free_deliveries_per_cycle' => 2, 'display_price' => 5, 'is_active' => true]);
        $plan->forceFill(['is_active' => true, 'free_deliveries_per_cycle' => 2])->save();
        app(StorePlusDiscounts::class)->flush();
        PlusStoreDiscount::query()->updateOrCreate(['plus_plan_id' => $plan->id, 'store_id' => $this->branch->store_id], ['discount_type' => 'percent', 'discount_value' => '15', 'is_active' => true]);
        PlusMembership::query()->where('user_id', $this->customer->id)->doesntExist() || $this->fail('customer 6 already has PLUS');
        app(PlusService::class)->approveNew(PlusRequest::create(['user_id' => $this->customer->id, 'type' => 'new', 'requested_plan_id' => $plan->id]), $this->admin, PlusMembership::POLICY_MONTHLY);
        $used = fn () => (int) PlusCycle::query()->whereHas('membership', fn ($q) => $q->where('user_id', $this->customer->id))->sum('free_deliveries_used');

        $cart = $this->cart();
        $this->assertSame(['0.00', '85.00'], [$cart['fulfillment']['pickup']['quote']['delivery_fee'], $cart['fulfillment']['pickup']['quote']['total']]);
        $order = $this->collected($this->placed([], $cart));
        $this->assertSame(['1500.0000', '8500.0000', false, 0], [(string) $order->plus_discount_amount, (string) $order->total, (bool) $order->free_delivery_applied, $used()]);
        // The member paid 85 in cash; the restaurant is still due its 90.
        $this->assertSame(['9000.0000', '8500.0000', '500.0000'], $this->sale($order));
    }

    public function test_public_offers_and_packages_keep_their_prices_and_split(): void
    {
        $product = $this->product();
        Offer::query()->create(['store_id' => $this->branch->store_id, 'branch_id' => $this->branch->id, 'product_id' => $product->id, 'title' => ['en' => 'Offer', 'ar' => 'عرض'],
            'discount_type' => 'percent', 'discount_value' => '20', 'starts_at' => now()->subDay(), 'ends_at' => now()->addDay(), 'is_active' => true, 'funded_by' => 'restaurant', 'created_by_admin_id' => $this->admin->id]);
        $order = $this->collected($this->placed([], $this->cart($product)));
        $this->assertSame(['8000.0000', '2000.0000'], [(string) $order->total, (string) $order->offer_discount_total]);
        [$payable, $cash, $amount] = $this->sale($order);
        $this->assertSame(['8000.0000', bcsub($payable, '8000', 4)], [$cash, $amount]);

        $package = StorePackage::query()->create(['store_id' => $this->branch->store_id, 'name' => ['en' => 'Box', 'ar' => 'صندوق'], 'price_currency' => 'SYP', 'price_amount' => '15000', 'is_active' => true, 'sort_order' => 0]);
        $package->items()->create(['product_id' => $this->product()->id, 'quantity' => 2]);
        $package->branches()->create(['branch_id' => $this->branch->id, 'is_available' => true]);
        $cart = $this->api($this->token)->postJson('/api/v1/customer/cart/packages', ['branch_id' => $this->branch->id, 'package_id' => $package->id, 'quantity' => 1])->assertOk()->json('data.cart');
        $this->assertSame('150.00', $cart['fulfillment']['pickup']['quote']['total']);
        $order = $this->collected($this->placed([], $cart));
        $this->assertSame(['13500.0000', '15000.0000', '-1500.0000'], $this->sale($order));
    }

    public function test_the_restaurant_account_is_settled_once(): void
    {
        $order = $this->collected($this->placed());
        $service = app(StoreSettlementService::class);
        $store = $this->branch->store;
        try {
            $service->settle($store, $order->currency_id, '-999', $this->admin, 'settle-0');
            $this->fail('settled an amount the administrator did not see');
        } catch (BusinessRuleException $e) {
            $this->assertSame('balance_changed', $e->errorCode);
        }
        $settlement = $service->settle($store, $order->currency_id, '-1000', $this->admin, 'settle-1', 'REC-7');
        $this->assertTrue($settlement->is($service->settle($store, $order->currency_id, '-1000', $this->admin, 'settle-1')));
        $this->assertSame([1, '-1000.0000', 1], [StoreSettlement::query()->count(), (string) $settlement->amount, $settlement->entries()->count()]);
        $this->assertTrue($service->balance($store->id, $order->currency_id)->isZero());
        try {
            $service->settle($store, $order->currency_id, '0', $this->admin, 'settle-2');
            $this->fail('settled nothing');
        } catch (BusinessRuleException $e) {
            $this->assertSame('nothing_to_settle', $e->errorCode);
        }

        $limited = Admin::factory()->create(['is_active' => true]);
        foreach ([
            fn () => $service->adjust($store, $order->currency_id, '5', 'not allowed at all', $limited, 'adj-x'),
            fn () => app(FulfilmentService::class)->handOverByAdmin($order, $limited, '000000', null, true),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('no permission was needed');
            } catch (BusinessRuleException $e) {
                $this->assertSame(403, $e->getStatus());
            }
        }
    }
}
