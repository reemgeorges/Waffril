<?php

namespace Tests\Feature\Driver;

use App\Exceptions\BusinessRuleException;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Models\Admin;
use App\Models\AdminAuditLog;
use App\Models\Driver;
use App\Models\Order;
use App\Models\OrderRestaurantPayment;
use App\Models\RestaurantPaymentCheck;
use App\Models\RestaurantPaymentClaim;
use App\Services\Driver\DriverCashSettlementService;
use App\Services\Driver\DriverDeliveryService;
use App\Services\Driver\RestaurantPaymentClaimService;
use App\Services\Driver\RestaurantPaymentHoldService;
use App\Services\Order\OrderAdminService;
use App\Support\Settings\PlatformSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Feature\Admin\AdminPanelTestCase;
use Tests\Support\WaffrliFixtures;

/**
 * WAFFRLI (driver phase 7.1) — nobody pays the restaurant while somebody
 * else may already have paid: a claim under review, or an order taken from
 * a driver whose phone may hold a payment the server does not know.
 */
class RestaurantPaymentHoldTest extends AdminPanelTestCase
{
    use WaffrliFixtures;

    private Admin $admin;

    private Driver $first;

    private Driver $second;

    private $branchModel;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfDay()->addHours(9));
        $this->admin = $this->superAdmin();
        $city = $this->city();
        $this->branchModel = $this->branch($this->store(), $city);
        [$this->first, $this->second] = [$this->driver($city), $this->driver($city)];
    }

    private function assigned(?string $payable = '6'): Order
    {
        $order = $this->order($this->customer(), $this->branchModel, '9', ['cash' => '9']);
        $order->forceFill(['restaurant_payable_amount' => $payable])->save();
        app(OrderAdminService::class)->accept($order, $this->admin, 20);

        return app(OrderAdminService::class)->assignDriver($order->fresh(), $this->first, $this->admin)->fresh();
    }

    private function movedToSecond(?string $statement, ?string $payable = '6'): Order
    {
        return app(OrderAdminService::class)->assignDriver($this->assigned($payable), $this->second, $this->admin, $statement)->fresh();
    }

    private function as(Driver $driver): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$driver->createToken('t', ['driver', '*'])->plainTextToken, 'Accept-Language' => 'en']);
    }

    private function pay(Order $order, Driver $driver)
    {
        return $this->as($driver)->postJson("/api/v1/driver/orders/{$order->id}/restaurant-payment", ['amount' => '6']);
    }

    private function claim(Order $order, Driver $driver, ?string $operation = null)
    {
        return $this->as($driver)->postJson('/api/v1/driver/restaurant-payment-claims', ['order_id' => $order->id, 'amount' => '6', 'operation_id' => $operation ?? (string) Str::uuid()]);
    }

    private function claimOf(Order $order, Driver $driver): RestaurantPaymentClaim
    {
        return RestaurantPaymentClaim::query()->where('order_id', $order->id)->where('driver_id', $driver->id)->sole();
    }

    private function state(Order $order, Driver $driver): array
    {
        return $this->as($driver)->getJson("/api/v1/driver/orders/{$order->id}")->assertOk()->json('data.order.payment.restaurant_payment');
    }

    private function events(Driver $driver): array
    {
        // Sorted by name: notifications of the same second have no fixed order.
        return $driver->notifications()->pluck('type')->filter(fn ($t) => str_starts_with($t, 'driver.restaurant_payment_'))->countBy()->sortKeys()->all();
    }

    public function test_a_pending_claim_stops_the_next_drivers_payment_until_it_is_rejected(): void
    {
        $order = $this->movedToSecond('not_paid');
        $free = $this->state($order, $this->second);
        $this->assertSame([true, false, null, null, 'pending'], [$free['can_confirm'], $free['on_hold'], $free['hold'], $free['confirmed_by_me'], $free['status']]);

        $this->claim($order, $this->first)->assertOk();
        $held = $this->state($order, $this->second);
        // `status` is unchanged for older apps; they already obey can_confirm and show the message.
        $this->assertSame(['pending', false, true, 'claim_under_review', false], [$held['status'], $held['can_confirm'], $held['on_hold'], $held['hold']['reason'], $held['hold']['claimed_by_me']]);
        $this->assertSame(['driver.restaurant_payment_on_hold' => 1], $this->events($this->second));
        $this->claim($order, $this->first)->assertOk()->assertJsonPath('data.replayed', true);
        $this->assertSame(['driver.restaurant_payment_on_hold' => 1], $this->events($this->second), 'a repeat says nothing new');

        $this->pay($order, $this->second)->assertStatus(409)->assertJsonPath('error_code', 'restaurant_payment_on_hold')
            ->assertJsonPath('data.restaurant_payment.hold.reason', 'claim_under_review');
        $this->assertSame(0, OrderRestaurantPayment::count());
        // Neither the other driver nor the reviewer is named.
        $this->assertStringNotContainsString($this->first->name, $this->as($this->second)->getJson('/api/v1/driver/orders/active')->content());

        // The order itself goes on.
        app(DriverDeliveryService::class)->pickUp($this->second, $order->id);
        $this->assertTrue($this->state($order, $this->second)['on_hold']);

        app(RestaurantPaymentClaimService::class)->reject($this->claimOf($order, $this->first), $this->admin, 'The restaurant received nothing');
        $this->assertSame(['driver.restaurant_payment_on_hold' => 1, 'driver.restaurant_payment_released' => 1], $this->events($this->second));
        $this->pay($order, $this->second)->assertOk()->assertJsonPath('data.replayed', false)->assertJsonPath('data.order.payment.restaurant_payment.confirmed_by_me', true);
        $this->assertSame($this->second->id, (int) OrderRestaurantPayment::query()->sole()->driver_id);
    }

    public function test_a_rejected_driver_who_really_pays_later_is_heard_again(): void
    {
        $order = $this->movedToSecond('not_paid');
        $this->claim($order, $this->first, $old = (string) Str::uuid())->assertOk();
        app(RestaurantPaymentClaimService::class)->reject($claim = $this->claimOf($order, $this->first), $this->admin, 'Nothing arrived');
        $this->assertNull($this->state($order, $this->second)['hold']);

        // The same request again is only an answer: the rejection stands and nobody is stopped.
        $this->claim($order, $this->first, strtoupper($old))->assertOk()->assertJsonPath('data.replayed', true)->assertJsonPath('data.claim.status', 'rejected');
        $this->assertFalse($this->state($order, $this->second)['on_hold']);

        // Another payment waits for a decision, on the same claim, and stops the next driver.
        $alerts = $this->admin->notifications()->count();
        $new = (string) Str::uuid();
        $this->claim($order, $this->first, $new)->assertOk()->assertJsonPath('data.replayed', false)->assertJsonPath('data.claim.id', $claim->id)
            ->assertJsonPath('data.claim.status', 'pending')->assertJsonPath('data.claim.operation_id', $new)->assertJsonPath('data.claim.review_note', null);
        $this->assertSame($alerts + 1, $this->admin->notifications()->count());
        $this->pay($order, $this->second)->assertStatus(409)->assertJsonPath('error_code', 'restaurant_payment_on_hold');
        $this->claim($order, $this->first, $new)->assertJsonPath('data.replayed', true);
        $this->claim($order, $this->first, $old)->assertJsonPath('data.replayed', true)->assertJsonPath('data.claim.status', 'pending');
        $kept = $claim->fresh()->earlier_statements;
        $this->assertSame([[$old, 'rejected', 'Nothing arrived', $this->admin->id]], array_map(fn ($s) => [$s['operation_id'], $s['status'], $s['review_note'], $s['reviewed_by_admin_id']], $kept));

        // Rejected twice: neither old request opens it again.
        app(RestaurantPaymentClaimService::class)->reject($claim->fresh(), $this->admin, 'Still nothing');
        foreach ([$old, $new] as $decided) {
            $this->claim($order, $this->first, $decided)->assertJsonPath('data.replayed', true)->assertJsonPath('data.claim.status', 'rejected');
        }
        $this->claim($order, $this->first)->assertJsonPath('data.claim.status', 'pending');
        app(RestaurantPaymentClaimService::class)->approve($claim->fresh(), $this->admin, 'Receipt seen');
        $this->assertSame($this->first->id, (int) OrderRestaurantPayment::query()->sole()->driver_id);
        $this->claim($order, $this->first)->assertJsonPath('data.replayed', true)->assertJsonPath('data.claim.status', 'approved');
    }

    public function test_a_rejected_driver_who_has_the_order_confirms_normally_when_nothing_is_on_hold(): void
    {
        $order = $this->movedToSecond('not_paid');
        $this->claim($order, $this->first)->assertOk();
        app(RestaurantPaymentClaimService::class)->reject($this->claimOf($order, $this->first), $this->admin, 'Nothing arrived');
        $order = app(OrderAdminService::class)->assignDriver($order->fresh(), $this->first, $this->admin, 'unknown')->fresh();

        // On hold because of the second driver: the first one really paid now.
        $this->pay($order, $this->first)->assertStatus(409)->assertJsonPath('error_code', 'restaurant_payment_on_hold');
        $this->claim($order, $this->first)->assertOk()->assertJsonPath('data.replayed', false)->assertJsonPath('data.claim.status', 'pending');
        $this->assertTrue($this->state($order, $this->first)['hold']['claimed_by_me']);
        app(RestaurantPaymentClaimService::class)->reject($this->claimOf($order, $this->first), $this->admin, 'Not yet');
        app(RestaurantPaymentHoldService::class)->clear($order, $this->admin, 'Asked the second driver');

        $this->claim($order, $this->first)->assertStatus(409)->assertJsonPath('error_code', 'restaurant_payment_still_possible');
        $this->pay($order, $this->first)->assertOk();
        $this->claim($order, $this->first)->assertStatus(409)->assertJsonPath('error_code', 'restaurant_payment_already_confirmed');
        $this->assertSame(1, OrderRestaurantPayment::count());
    }

    public function test_the_order_says_that_another_driver_had_it_before(): void
    {
        $order = $this->assigned();
        $this->assertFalse($this->state($order, $this->first)['reassigned']);
        $order = app(OrderAdminService::class)->assignDriver($order, $this->second, $this->admin, 'not_paid')->fresh();
        $this->assertSame([true, false], [($s = $this->state($order, $this->second))['reassigned'], $s['on_hold']]);
        $this->pay($order, $this->second)->assertJsonPath('data.order.payment.restaurant_payment.reassigned', true);
    }

    public function test_an_approved_claim_covers_the_order_and_belongs_to_the_driver_who_paid(): void
    {
        $order = $this->movedToSecond('not_paid');
        $this->claim($order, $this->first)->assertOk();
        app(RestaurantPaymentClaimService::class)->approve($this->claimOf($order, $this->first), $this->admin);
        $state = $this->state($order, $this->second);
        $this->assertSame(['confirmed', false, false, false], [$state['status'], $state['confirmed_by_me'], $state['can_confirm'], $state['on_hold']]);
        $this->assertSame(['driver.restaurant_payment_covered' => 1, 'driver.restaurant_payment_on_hold' => 1], $this->events($this->second));
        // Same answer as before for a repeat, now saying whose payment it is.
        $this->pay($order, $this->second)->assertOk()->assertJsonPath('data.replayed', true)->assertJsonPath('data.order.payment.restaurant_payment.confirmed_by_me', false);

        $settle = fn (Driver $driver) => (float) app(DriverCashSettlementService::class)->prepare($driver, $this->usd(), now(PlatformSettings::timezone())->toDateString(), $this->admin)->restaurant_paid_amount;
        $this->assertEquals([6, 0], [$settle($this->first), $settle($this->second)]);
    }

    public function test_an_unknown_answer_stops_the_payment_before_any_claim_arrives(): void
    {
        $order = $this->movedToSecond(null);
        $this->assertSame('previous_driver_check', $this->state($order, $this->second)['hold']['reason']);
        $this->assertSame(['driver.restaurant_payment_on_hold' => 1], $this->events($this->second));
        $this->assertSame(1, $this->admin->notifications()->get()->filter(fn ($n) => ($n->data['viewData']['waffrli_alert'] ?? null) === 'driver.restaurant_payment_check')->count());
        $this->pay($order, $this->second)->assertStatus(409)->assertJsonPath('error_code', 'restaurant_payment_on_hold');

        // The phone of the first driver comes back: the claim replaces the question.
        $this->claim($order, $this->first)->assertOk();
        $this->assertSame('claimed', RestaurantPaymentCheck::query()->sole()->status);
        $this->assertSame('claim_under_review', $this->state($order, $this->second)['hold']['reason']);
        $this->assertSame(['driver.restaurant_payment_on_hold' => 2], $this->events($this->second));

        // Another order: the first driver did not pay.
        $other = $this->movedToSecond('unknown');
        $clerk = $this->employee(['orders.view']);
        foreach ([[$clerk, 'x', 403], [$this->admin, ' ', 422]] as [$who, $note, $status]) {
            try {
                app(RestaurantPaymentHoldService::class)->clear($other, $who, $note);
                $this->fail('must be refused');
            } catch (BusinessRuleException $e) {
                $this->assertSame($status, $e->getStatus());
            }
        }
        app(RestaurantPaymentHoldService::class)->clear($other, $this->employee(['orders.view', 'orders.assign']), 'The restaurant, by phone');
        $this->assertSame(1, $this->events($this->second)['driver.restaurant_payment_released']);
        $this->pay($other, $this->second)->assertOk();
        $this->assertTrue(AdminAuditLog::query()->where('action', 'restaurant_payment_check.cleared')->exists());
    }

    public function test_the_hold_survives_an_unassignment_and_ends_when_the_order_returns(): void
    {
        $order = app(OrderAdminService::class)->unassignDriver($this->assigned(), $this->admin);
        $this->assertSame('open', RestaurantPaymentCheck::query()->sole()->status);
        $order = app(OrderAdminService::class)->assignDriver($order->fresh(), $this->second, $this->admin)->fresh();
        $this->pay($order, $this->second)->assertStatus(409);
        // Back to the first driver, who knows; but now the second one is the open question.
        $order = app(OrderAdminService::class)->assignDriver($order, $this->first, $this->admin, 'not_paid')->fresh();
        $this->assertFalse($this->state($order, $this->first)['on_hold']);
        $this->pay($order, $this->first)->assertOk()->assertJsonPath('data.order.payment.restaurant_payment.confirmed_by_me', true);
        // A recorded payment leaves no question when the order moves again.
        $order = app(OrderAdminService::class)->assignDriver($order->fresh(), $this->second, $this->admin)->fresh();
        $this->assertSame(['confirmed', false], [($state = $this->state($order, $this->second))['status'], $state['confirmed_by_me']]);
    }

    public function test_both_drivers_paid_and_only_one_payment_is_recorded(): void
    {
        $order = $this->movedToSecond(null);
        $this->claim($order, $this->first)->assertOk();
        // The second driver paid before reading the message: a claim is possible although the order is with them.
        $this->claim($order, $this->second)->assertOk();
        $this->assertSame([true, true], [($state = $this->state($order, $this->second))['on_hold'], $state['hold']['claimed_by_me']]);
        app(RestaurantPaymentClaimService::class)->reject($this->claimOf($order, $this->first), $this->admin, 'The restaurant returns the money');
        $this->assertTrue($this->state($order, $this->second)['on_hold'], 'the second claim still waits');
        $this->assertArrayNotHasKey('driver.restaurant_payment_released', $this->events($this->second));
        app(RestaurantPaymentClaimService::class)->approve($this->claimOf($order, $this->second), $this->admin);
        $this->assertSame([$this->second->id], OrderRestaurantPayment::query()->pluck('driver_id')->map(fn ($id) => (int) $id)->all());
        $this->assertTrue($this->state($order, $this->second)['confirmed_by_me']);
    }

    public function test_the_operations_team_states_a_payment_the_driver_could_not(): void
    {
        $order = $this->movedToSecond('paid');
        $claim = $this->claimOf($order, $this->first);
        $this->assertSame(['pending', $this->admin->id, '6.0000', 0], [$claim->status, (int) $claim->submitted_by_admin_id, $claim->amount, OrderRestaurantPayment::count()]);
        $this->assertSame(['driver.restaurant_payment_on_hold' => 1], $this->events($this->second));
        $this->pay($order, $this->second)->assertStatus(409);
        // The driver's own late request finds the same claim; it is never counted twice.
        $this->claim($order, $this->first)->assertOk()->assertJsonPath('data.replayed', true)->assertJsonPath('data.claim.submitted_by_operations', true);

        $this->as($this->first)->getJson("/api/v1/driver/restaurant-payment-claims/{$claim->id}")->assertOk()->assertJsonPath('data.claim.id', $claim->id);
        $this->as($this->second)->getJson("/api/v1/driver/restaurant-payment-claims/{$claim->id}")->assertNotFound();
        app(RestaurantPaymentClaimService::class)->approve($claim, $this->admin);
        $stored = collect($this->as($this->first)->getJson('/api/v1/driver/notifications')->assertOk()->json('data.notifications'));
        $this->assertSame($claim->id, $stored->firstWhere('event', 'driver.restaurant_payment_claim_approved')['claim_id']);
        $this->assertNull($stored->firstWhere('event', 'driver.order_assigned')['claim_id'] ?? null);
    }

    public function test_orders_without_a_restaurant_payment_are_never_held(): void
    {
        foreach ([null, '0'] as $payable) {
            $this->assertFalse($this->state($this->movedToSecond(null, $payable), $this->second)['on_hold']);
        }
        $this->assertSame(0, RestaurantPaymentCheck::count());
    }

    public function test_the_list_of_active_orders_costs_no_query_per_order(): void
    {
        $count = function (): int {
            $request = $this->as($this->second);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $request->getJson('/api/v1/driver/orders/active')->assertOk();

            return collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'restaurant_payment'))->count();
        };
        $this->movedToSecond(null);
        $one = $count();
        $this->movedToSecond(null);
        $this->assertSame([3, 3], [$one, $count()]);
    }

    public function test_the_dashboard_asks_and_lets_operations_answer(): void
    {
        $order = $this->assigned();
        $this->actingAsAdmin($this->employee(['orders.view', 'orders.assign']));
        Livewire::test(ViewOrder::class, ['record' => $order->id])->callAction('assign', ['driver_id' => $this->second->id])
            ->assertHasActionErrors(['restaurant_payment' => 'required']);
        Livewire::test(ViewOrder::class, ['record' => $order->id])->callAction('assign', ['driver_id' => $this->second->id, 'restaurant_payment' => 'unknown'])->assertHasNoActionErrors();
        $this->assertNotNull(RestaurantPaymentHoldService::current($order->fresh()));
        Livewire::test(ViewOrder::class, ['record' => $order->id])->assertSee($this->first->name)->assertActionVisible('clearRestaurantPaymentCheck')
            ->callAction('clearRestaurantPaymentCheck', ['note' => 'The restaurant'])->assertHasNoActionErrors()->assertActionHidden('clearRestaurantPaymentCheck');
        $this->assertNull(RestaurantPaymentHoldService::current($order->fresh()));
        Livewire::test(ViewOrder::class, ['record' => $order->id])->callAction('recordRestaurantPayment', ['driver_id' => $this->first->id])->assertHasNoActionErrors();
        $this->assertSame('pending', $this->claimOf($order, $this->first)->status);
        $this->assertSame('claim_under_review', RestaurantPaymentHoldService::current($order->fresh())['reason']);
        Livewire::test(ViewOrder::class, ['record' => $order->id])->callAction('unassign', ['restaurant_payment' => 'not_paid'])->assertHasNoActionErrors();
        $this->assertNull($order->fresh()->driver_id);
    }
}
