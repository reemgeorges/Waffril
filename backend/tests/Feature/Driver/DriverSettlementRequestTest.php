<?php

namespace Tests\Feature\Driver;

use App\Exceptions\BusinessRuleException;
use App\Filament\Resources\DriverCashSettlements\Pages\ListDriverCashSettlements;
use App\Models\Admin;
use App\Models\AdminAuditLog;
use App\Models\Branch;
use App\Models\City;
use App\Models\Driver;
use App\Models\DriverCashSettlement;
use App\Models\DriverCashSettlementReceipt;
use App\Models\DriverTrip;
use App\Models\Order;
use App\Models\RestaurantPaymentCheck;
use App\Services\Driver\DriverCashSettlementService;
use App\Services\Driver\DriverDeliveryService;
use App\Services\Driver\DriverSettlementRequestService;
use App\Services\Driver\RestaurantPaymentService;
use App\Services\Order\OrderAdminService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Feature\Admin\AdminPanelTestCase;
use Tests\Support\WaffrliFixtures;

/** WAFFRLI (2027-01-01) — the driver asks for a settlement: closed at once only when nobody owes anything. */
class DriverSettlementRequestTest extends AdminPanelTestCase
{
    use WaffrliFixtures;

    private City $cityModel;

    private Branch $branchModel;

    private Driver $driverModel;

    private Admin $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfDay()->addHours(9));
        $this->cityModel = $this->city();
        $this->branchModel = $this->branch($this->store(), $this->cityModel);
        $this->driverModel = $this->driver($this->cityModel);
        $this->admin = $this->superAdmin();
        $this->usd();
    }

    private function assigned(string $total = '9', ?string $payable = '6', array $payments = ['cash' => '9']): Order
    {
        $order = $this->order($this->customer(), $this->branchModel, $total, $payments);
        $order->forceFill(['restaurant_payable_amount' => $payable])->save();
        app(OrderAdminService::class)->accept($order, $this->admin, 20);

        return app(OrderAdminService::class)->assignDriver($order->fresh(), $this->driverModel, $this->admin)->fresh();
    }

    private function complete(Order $order, ?string $payRestaurant, string $cash): void
    {
        if ($payRestaurant !== null) {
            app(RestaurantPaymentService::class)->confirm($this->driverModel, $order->id, $payRestaurant, 'USD', (string) Str::uuid());
        }
        app(DriverDeliveryService::class)->pickUp($this->driverModel, $order->id);
        app(DriverDeliveryService::class)->deliver($this->driverModel, $order->id, $cash, null, null);
    }

    private function ask(string $locale = 'ar')
    {
        $token = $this->driverModel->createToken('settle', ['driver', '*'])->plainTextToken;
        $this->app['auth']->forgetGuards();

        return $this->withToken($token)->withHeaders(['Accept-Language' => $locale])->postJson('/api/v1/driver/cash/settlements');
    }

    private function history()
    {
        $token = $this->driverModel->createToken('history', ['driver', '*'])->plainTextToken;
        $this->app['auth']->forgetGuards();

        return $this->withToken($token)->getJson('/api/v1/driver/cash/settlements')->assertOk()->json('data.settlements');
    }

    public function test_a_driver_who_owes_nothing_is_settled_at_once_and_only_once(): void
    {
        $first = $this->ask()->assertOk()
            ->assertJsonPath('data.outcome', 'completed_automatically')
            ->assertJsonPath('data.message', 'تمت التسوية تلقائياً، لا توجد مبالغ مالية مستحقة.')
            ->assertJsonPath('data.unresolved', [])
            ->assertJsonPath('data.settlements.0.status', 'settled')
            ->assertJsonPath('data.settlements.0.completed_automatically', true)
            ->assertJsonPath('data.settlements.0.completion_label', 'تسوية تلقائية — الرصيد صفر');
        $this->assertNotNull($first->json('data.settlements.0.settled_at'));

        $second = $this->ask('en')->assertOk()->assertJsonPath('data.outcome', 'completed_automatically')
            ->assertJsonPath('data.message', 'Settlement completed automatically. No outstanding amounts are due.');
        $this->assertSame($first->json('data.settlements.0.id'), $second->json('data.settlements.0.id'));
        $this->assertSame($first->json('data.settlements.0.settled_at'), $second->json('data.settlements.0.settled_at'));

        $row = DriverCashSettlement::query()->sole();
        $this->assertNull($row->settled_by_admin_id);
        $this->assertSame(0, DriverCashSettlementReceipt::query()->count(), 'No payment was invented.');
        $log = AdminAuditLog::query()->where('action', 'settlement.auto_completed')->sole();
        $this->assertNull($log->admin_id);
        $this->assertSame('zero_balance', $log->properties['reason']);
        $this->assertSame([$row->id], array_column($this->history(), 'id'));
        $this->assertSame(0, DB::table('notifications')->where('data', 'like', '%driver.settlement_requested%')->count(), 'Nothing for an administrator to do.');
    }

    public function test_cash_equal_to_the_restaurant_payment_is_balanced(): void
    {
        $order = $this->assigned('9', '9');
        $this->complete($order, '9', '9');
        $this->ask()->assertOk()->assertJsonPath('data.outcome', 'completed_automatically')
            ->assertJsonPath('data.settlements.0.expected_amount', '9.00')->assertJsonPath('data.settlements.0.restaurant_paid_amount', '9.00')
            ->assertJsonPath('data.settlements.0.remaining_amount', '0.00');
        $row = DriverCashSettlement::query()->sole();
        $this->assertSame($row->id, (int) $order->payments()->first()->driver_cash_settlement_id);
        $this->assertSame($row->id, (int) $order->restaurantPayment()->first()->driver_cash_settlement_id);
        $summary = $this->app->make(DriverSettlementRequestService::class);
        $this->assertSame([], $summary->unresolved($this->driverModel->id));

        // New cash later the same day opens the day again; nothing is hidden behind the automatic closure.
        $this->travel(1)->hours();
        $this->complete($this->assigned('9', '6'), '6', '9');
        $this->ask()->assertOk()->assertJsonPath('data.outcome', 'pending_review')->assertJsonPath('data.settlements.0.id', $row->id)
            ->assertJsonPath('data.settlements.0.status', 'open')->assertJsonPath('data.settlements.0.completed_automatically', false)->assertJsonPath('data.settlements.0.remaining_amount', '3.00');
        $this->assertNull($row->fresh()->completion);
    }

    public function test_a_driver_who_owes_cash_keeps_the_existing_workflow(): void
    {
        $this->complete($this->assigned(), '6', '9');
        foreach ([1, 2] as $attempt) {
            $this->ask()->assertOk()->assertJsonPath('data.outcome', 'pending_review')->assertJsonPath('data.message', 'تم إرسال طلب التسوية إلى الإدارة للمراجعة.')
                ->assertJsonPath('data.settlements.0.remaining_amount', '3.00')->assertJsonPath('data.settlements.0.settled_at', null);
        }
        $row = DriverCashSettlement::query()->sole();
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'settlement.requested')->count());
        $this->assertGreaterThan(0, DB::table('notifications')->where('data', 'like', '%driver.settlement_requested%')->count());

        $this->refused(fn () => app(DriverSettlementRequestService::class)->closeReviewed($row, $this->admin, 'no'), 409);
        app(DriverCashSettlementService::class)->recordPayment($row, '3', null, $this->admin, (string) Str::uuid());
        $this->ask()->assertOk()->assertJsonPath('data.outcome', 'already_settled')->assertJsonPath('data.settlements.0.completed_automatically', false);
        $this->assertSame($this->admin->id, $row->fresh()->settled_by_admin_id);
        $this->assertSame(1, DriverCashSettlementReceipt::query()->count());
    }

    public function test_a_driver_the_platform_owes_waits_for_the_reimbursement(): void
    {
        $user = $this->customer();
        $order = $this->assigned('9', '10');
        $this->complete($order, '10', '9');
        $this->ask()->assertOk()->assertJsonPath('data.outcome', 'pending_review')->assertJsonPath('data.settlements.0.reimbursement_due_amount', '1.00');
        $this->assertSame(DriverCashSettlement::STATUS_OPEN, DriverCashSettlement::query()->sole()->status);
        $this->assertNotNull($user);
    }

    public function test_days_are_never_offset_against_each_other(): void
    {
        $this->complete($this->assigned('9', '6'), '6', '9');       // +3
        $this->travel(1)->days();
        $this->complete($this->assigned('9', '12'), '12', '9');     // −3
        $this->ask()->assertOk()->assertJsonPath('data.outcome', 'pending_review')->assertJsonCount(2, 'data.settlements');
        $this->assertSame(2, DriverCashSettlement::query()->where('status', 'open')->count());
    }

    public function test_zero_cash_with_something_unresolved_goes_to_review(): void
    {
        // Nothing collected yet: an order on the road with cash to collect and a restaurant to pay.
        $order = $this->assigned();
        $response = $this->ask()->assertOk()->assertJsonPath('data.outcome', 'pending_review')->assertJsonPath('data.settlements.0.remaining_amount', '0.00');
        $this->assertSame(['cash_to_collect' => 1, 'restaurant_payment_pending' => 1], collect($response->json('data.unresolved'))->pluck('count', 'code')->all());

        // Delivered, balanced, but another order's restaurant payment is being checked.
        $this->complete($order, null, '9');
        $this->assertArrayHasKey('restaurant_payment_pending', app(DriverSettlementRequestService::class)->unresolved($this->driverModel->id), 'Delivered without saying who paid the restaurant.');
    }

    public function test_an_unresolved_hold_or_unpaid_earnings_stop_the_automatic_closure_until_a_review(): void
    {
        $order = $this->order($this->customer(), $this->branchModel, '9');
        $check = new RestaurantPaymentCheck;
        $check->forceFill(['order_id' => $order->id, 'driver_id' => $this->driverModel->id, 'status' => 'open', 'opened_at' => now()])->save();
        $this->ask()->assertOk()->assertJsonPath('data.outcome', 'pending_review')->assertJsonPath('data.unresolved.0.code', 'restaurant_payment_hold')
            ->assertJsonPath('data.unresolved.0.label', 'دفعات مطاعم قيد التحقق');
        $check->forceFill(['status' => 'cleared'])->save();

        $trip = DriverTrip::query()->create(['driver_id' => $this->driverModel->id, 'status' => 'completed', 'start_source' => 'office', 'started_at' => now(), 'completed_at' => now(),
            'settlement_status' => DriverTrip::SETTLEMENT_PENDING, 'total_amount' => '100']);
        $this->ask()->assertJsonPath('data.outcome', 'pending_review')->assertJsonPath('data.unresolved.0.code', 'trip_earnings_unsettled');

        // The administrator sees it in the queue, checks, and closes it without a payment.
        $row = DriverCashSettlement::query()->sole();
        $this->actingAsAdmin($this->admin);
        Livewire::test(ListDriverCashSettlements::class)->assertCanSeeTableRecords([$row])
            ->callTableAction('closeZero', $row, ['note' => 'Earnings are paid at the end of the week'])->assertHasNoTableActionErrors();
        $row->refresh();
        $this->assertSame([DriverCashSettlement::STATUS_SETTLED, DriverCashSettlement::COMPLETION_ZERO_REVIEWED, $this->admin->id], [$row->status, $row->completion, $row->settled_by_admin_id]);
        $this->assertSame(0, DriverCashSettlementReceipt::query()->count());
        $this->assertSame('pending_review', $this->ask()->json('data.outcome'), 'Still something to review; the closed day is not touched.');

        $trip->forceFill(['settlement_status' => DriverTrip::SETTLEMENT_SETTLED])->save();
        $this->travel(1)->days();
        $this->ask()->assertJsonPath('data.outcome', 'completed_automatically');
    }

    public function test_automatic_settlements_are_in_the_completed_list_not_in_the_queue(): void
    {
        $this->ask()->assertOk();
        $row = DriverCashSettlement::query()->sole();
        $this->actingAsAdmin($this->admin);
        app()->setLocale('ar');
        Livewire::test(ListDriverCashSettlements::class)->assertCanNotSeeTableRecords([$row])
            ->set('activeTab', 'completed')->assertCanSeeTableRecords([$row])->assertSee('تسوية تلقائية — الرصيد صفر');
    }

    public function test_only_a_signed_in_driver_may_ask(): void
    {
        $this->postJson('/api/v1/driver/cash/settlements')->assertUnauthorized();
        $this->assertSame(0, DriverCashSettlement::query()->count());
    }

    private function refused(\Closure $action, int $status): void
    {
        try {
            $action();
            $this->fail('Must be refused.');
        } catch (BusinessRuleException $e) {
            $this->assertSame($status, $e->getStatus());
        }
    }
}
