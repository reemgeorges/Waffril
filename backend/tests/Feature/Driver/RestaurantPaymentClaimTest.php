<?php

namespace Tests\Feature\Driver;

use App\Exceptions\BusinessRuleException;
use App\Filament\Resources\RestaurantPaymentClaims\Pages\ListRestaurantPaymentClaims;
use App\Models\Admin;
use App\Models\AdminAuditLog;
use App\Models\Driver;
use App\Models\Order;
use App\Models\OrderRestaurantPayment;
use App\Models\RestaurantPaymentClaim;
use App\Services\Driver\DriverCashSettlementService;
use App\Services\Driver\DriverDeliveryService;
use App\Services\Driver\RestaurantPaymentClaimService;
use App\Services\Driver\RestaurantPaymentService;
use App\Services\Order\OrderAdminService;
use App\Support\Settings\PlatformSettings;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Feature\Admin\AdminPanelTestCase;
use Tests\Support\WaffrliFixtures;

/**
 * WAFFRLI (driver phase 7) — a restaurant payment made while the phone was
 * offline: stated by the driver, decided only by an administrator, counted once.
 */
class RestaurantPaymentClaimTest extends AdminPanelTestCase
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

    /** Phase 7.1: the administrator says that the first driver did not pay (their phone knows better). */
    private function reassigned(): Order
    {
        return app(OrderAdminService::class)->assignDriver($this->assigned(), $this->second, $this->admin, 'not_paid')->fresh();
    }

    private function cancelled(): Order
    {
        $order = $this->assigned();
        app(OrderAdminService::class)->cancelByAdmin($order, $this->admin, ['reason_code' => 'other']);

        return $order->fresh();
    }

    private function as(Driver $driver): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$driver->createToken('t', ['driver', '*'])->plainTextToken, 'Accept-Language' => 'en']);
    }

    private function claim(Order $order, ?Driver $driver = null, array $body = [])
    {
        return $this->as($driver ?? $this->first)->postJson('/api/v1/driver/restaurant-payment-claims', $body + ['order_id' => $order->id, 'amount' => '6', 'operation_id' => (string) Str::uuid(), 'paid_at' => now()->subMinutes(20)->toIso8601String()]);
    }

    private function decided(Order $order): RestaurantPaymentClaim
    {
        return RestaurantPaymentClaim::query()->where('order_id', $order->id)->firstOrFail();
    }

    private function service(): RestaurantPaymentClaimService
    {
        return app(RestaurantPaymentClaimService::class);
    }

    private function refused(int $status, ?string $code, \Closure $action): void
    {
        try {
            $action();
        } catch (BusinessRuleException $e) {
            $this->assertSame([$status, $code], [$e->getStatus(), $e->errorCode]);

            return;
        }
        $this->fail('The action must be refused.');
    }

    public function test_a_payment_after_a_reassignment_waits_for_an_administrator_and_is_counted_once(): void
    {
        $order = $this->reassigned();
        $this->as($this->first)->postJson("/api/v1/driver/orders/{$order->id}/restaurant-payment", ['amount' => '6'])->assertNotFound();
        $operation = (string) Str::uuid();
        $claim = $this->claim($order, body: ['operation_id' => $operation, 'note' => 'No signal in the shop'])->assertOk()->assertJsonPath('data.replayed', false)->json('data.claim');
        $this->assertSame(['pending', 'Pending', '6.00', $order->order_number, null], [$claim['status'], $claim['status_label'], $claim['amount'], $claim['order_number'], $claim['reviewed_at']]);
        // The same request again, and again under another id after a reinstall.
        $this->claim($order, body: ['operation_id' => $operation])->assertOk()->assertJsonPath('data.replayed', true)->assertJsonPath('data.claim.id', $claim['id']);
        $this->claim($order)->assertOk()->assertJsonPath('data.replayed', true);
        $this->assertSame([1, 0], [RestaurantPaymentClaim::count(), OrderRestaurantPayment::count()], 'nothing is recorded by the claim itself');
        $this->assertSame(1, $this->admin->notifications()->get()->filter(fn ($n) => ($n->data['viewData']['waffrli_alert'] ?? null) === 'driver.restaurant_payment_claim')->count());

        $this->travel(1)->days();
        $this->service()->approve($this->decided($order), $this->admin, 'The restaurant confirmed');
        $payment = OrderRestaurantPayment::query()->sole();
        $this->assertSame([$this->first->id, '6.0000', $operation, true], [(int) $payment->driver_id, $payment->amount, $payment->operation_id, $payment->confirmed_at->equalTo(now())]);
        $this->assertContains('driver.restaurant_payment_claim_approved', $this->first->notifications()->pluck('type')->all());
        // The driver who has the order is told, sees it confirmed and does not pay a second time.
        $this->assertContains('driver.restaurant_payment_covered', $this->second->notifications()->pluck('type')->all());
        $this->as($this->second)->getJson("/api/v1/driver/orders/{$order->id}")->assertJsonPath('data.order.payment.restaurant_payment.status', 'confirmed');
        $this->assertTrue(app(RestaurantPaymentService::class)->confirm($this->second, $order->id, '6', null, null)['replayed']);

        // The settlement rules are the existing ones; the payment belongs to the day of the approval.
        $settle = fn (Driver $driver) => app(DriverCashSettlementService::class)->prepare($driver, $this->usd(), now(PlatformSettings::timezone())->toDateString(), $this->admin);
        $this->assertEquals(['6', '6'], [(float) $settle($this->first)->restaurant_paid_amount, (float) $settle($this->first)->reimbursement_due_amount]);
        $this->assertEquals(0, (float) $settle($this->second)->restaurant_paid_amount);

        $this->refused(409, 'claim_already_decided', fn () => $this->service()->approve($this->decided($order), $this->admin));
        $this->refused(409, 'claim_already_decided', fn () => $this->service()->reject($this->decided($order), $this->admin, 'x'));
        $this->assertSame(['restaurant_payment_claim.submitted', 'restaurant_payment_claim.approved'], AdminAuditLog::query()->where('action', 'like', 'restaurant_payment_claim.%')->orderBy('id')->pluck('action')->all());
        $list = $this->as($this->first)->getJson('/api/v1/driver/restaurant-payment-claims?status=approved')->assertOk();
        $this->assertSame(['The restaurant confirmed', 1], [$list->json('data.claims.0.review_note'), $list->json('data.pagination.total')]);
        $this->assertStringNotContainsString($this->admin->name, $list->content());
        $this->as($this->second)->getJson('/api/v1/driver/restaurant-payment-claims')->assertJsonPath('data.pagination.total', 0);
    }

    public function test_cancelled_and_delivered_orders_can_be_stated_too(): void
    {
        $cancelled = $this->cancelled();
        $this->claim($cancelled)->assertOk();
        $this->service()->approve($this->decided($cancelled), $this->admin);
        $delivered = $this->assigned();
        app(DriverDeliveryService::class)->pickUp($this->first, $delivered->id);
        app(DriverDeliveryService::class)->deliver($this->first, $delivered->id, '9', null, null);
        $this->claim($delivered)->assertOk();
        $this->service()->approve($this->decided($delivered), $this->admin);
        $settlement = app(DriverCashSettlementService::class)->prepare($this->first, $this->usd(), now(PlatformSettings::timezone())->toDateString(), $this->admin);
        $this->assertEquals([9, 12, 3], [(float) $settlement->expected_amount, (float) $settlement->restaurant_paid_amount, (float) $settlement->reimbursement_due_amount]);
    }

    public function test_a_second_payment_of_the_same_order_is_never_added(): void
    {
        $order = $this->reassigned();
        // The second driver paid before the claim of the first one arrived.
        app(RestaurantPaymentService::class)->confirm($this->second, $order->id, '6', null, null);
        $this->claim($order)->assertOk();
        $this->refused(409, 'restaurant_payment_already_confirmed', fn () => $this->service()->approve($this->decided($order), $this->admin));
        $this->assertSame('pending', $this->decided($order)->status);
        $this->service()->reject($this->decided($order), $this->admin, 'The restaurant returns your money');
        $this->assertSame([$this->second->id], OrderRestaurantPayment::query()->pluck('driver_id')->all());
        $this->assertContains('driver.restaurant_payment_claim_rejected', $this->first->notifications()->pluck('type')->all());

        // A rejection by mistake can be corrected, as long as nobody else is recorded.
        $other = $this->cancelled();
        $this->claim($other)->assertOk();
        $this->service()->reject($this->decided($other), $this->admin, 'Not found');
        $this->assertSame('approved', $this->service()->approve($this->decided($other), $this->admin, 'Receipt found')->status);
    }

    public function test_what_cannot_be_stated(): void
    {
        $active = $this->assigned();
        $this->claim($active)->assertStatus(409)->assertJsonPath('error_code', 'restaurant_payment_still_possible');
        app(RestaurantPaymentService::class)->confirm($this->first, $active->id, '6', null, null);
        $this->claim($active)->assertStatus(409)->assertJsonPath('error_code', 'restaurant_payment_already_confirmed');

        $order = $this->cancelled();
        $this->claim($order, $this->second)->assertNotFound();
        $this->claim($order, body: ['amount' => '7'])->assertStatus(422)->assertJsonPath('error_code', 'restaurant_payment_amount_mismatch');
        $this->claim($order, body: ['currency' => 'SYP'])->assertStatus(422)->assertJsonPath('error_code', 'restaurant_payment_currency_mismatch');
        foreach ([['operation_id' => null], ['paid_at' => now()->addDays(2)->toIso8601String()], ['amount' => '-6']] as $bad) {
            $this->claim($order, body: $bad)->assertStatus(400);
        }
        $this->claim($order, body: ['operation_id' => $id = (string) Str::uuid()])->assertOk();
        $this->claim($order, body: ['amount' => '5'])->assertStatus(409)->assertJsonPath('error_code', 'restaurant_payment_claim_exists');
        $this->claim($this->cancelled(), body: ['operation_id' => $id])->assertStatus(409)->assertJsonPath('error_code', 'operation_id_reused');
        $old = $this->assigned(null);
        app(OrderAdminService::class)->cancelByAdmin($old, $this->admin, ['reason_code' => 'other']);
        $this->claim($old)->assertStatus(409)->assertJsonPath('error_code', 'restaurant_payment_not_applicable');
        $this->flushHeaders()->app['auth']->forgetGuards();
        $this->postJson('/api/v1/driver/restaurant-payment-claims', [])->assertUnauthorized();
    }

    public function test_only_an_administrator_of_settlements_decides(): void
    {
        $order = $this->cancelled();
        $this->claim($order)->assertOk();
        $clerk = $this->employee(['orders.view']);
        $this->refused(403, null, fn () => $this->service()->approve($this->decided($order), $clerk));
        $this->refused(422, null, fn () => $this->service()->reject($this->decided($order), $this->admin, ' '));

        $this->actingAsAdmin($clerk);
        Livewire::test(ListRestaurantPaymentClaims::class)->assertForbidden();
        $this->actingAsAdmin($this->employee(['settlements.manage']));
        Livewire::test(ListRestaurantPaymentClaims::class)->assertOk()->assertSee($order->order_number)
            ->callTableAction('approve', $this->decided($order), ['note' => 'ok'])->assertHasNoTableActionErrors()
            ->assertTableActionHidden('approve', $this->decided($order))->assertTableActionHidden('reject', $this->decided($order));
        $this->assertSame('approved', $this->decided($order)->status);
    }
}
