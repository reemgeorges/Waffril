<?php

namespace Tests\Feature\Customer;

use App\Models\Admin;
use App\Models\PlusPlan;
use App\Models\PlusRequest;
use App\Services\Order\OrderNumbers;
use App\Services\Plus\PlusService;
use Illuminate\Support\Facades\Hash;

class PlusPlanQuotaAndOrderNumberTest extends CustomerTestCase
{
    public function test_new_plus_cycle_uses_plan_quota_and_existing_plans_fall_back_to_platform_setting(): void
    {
        $plan = PlusPlan::where('code', 'demo-plus-basic')->firstOrFail();
        $plan->update(['free_deliveries_override' => 3, 'delivery_discount_percent_override' => 25]);
        $this->assertSame(25, PlusService::deliveryDiscountPercent($plan));
        $token = $this->loginCustomer($this->demoCustomer(7));
        $listed = collect($this->api($token)->getJson('/api/v1/customer/plus/plans')->assertOk()->json('data.plans'))->firstWhere('id', $plan->id);
        $this->assertSame(3, $listed['free_deliveries_per_cycle']);
        $this->assertSame(25, $listed['delivery_discount_percent']);
        $admin = Admin::create([
            'name' => 'PLUS test admin',
            'email' => 'plus-qa@example.test',
            'password' => Hash::make('not-a-real-password'),
            'is_active' => true,
        ]);
        $admin->assignRole(Admin::SUPER_ADMIN_ROLE);

        $request = PlusRequest::create([
            'user_id' => $this->demoCustomer(7)->id,
            'type' => PlusRequest::TYPE_NEW,
            'requested_plan_id' => $plan->id,
            'source' => 'customer',
            'status' => PlusRequest::STATUS_PENDING,
        ]);
        $cycle = app(PlusService::class)->approveNew($request, $admin, 'monthly');
        $this->assertSame(3, $cycle->free_deliveries_total);

        $this->assertEquals(25, PlusService::cycleDeliveryDiscountPercent($cycle));
        $plan->update(['free_deliveries_override' => 0, 'delivery_discount_percent_override' => 0]);
        $this->assertSame(0, PlusService::deliveryDiscountPercent($plan));
        // The confirmed cycle remains immutable after the plan is edited.
        $this->assertSame(3, $cycle->fresh()->free_deliveries_total);
        $this->assertEquals(25, PlusService::cycleDeliveryDiscountPercent($cycle->fresh()));
        $plan->update(['delivery_discount_percent_override' => null]);
        $this->assertSame(PlusService::deliveryDiscountPercent(), PlusService::deliveryDiscountPercent($plan));
    }

    public function test_order_numbers_are_wf_and_a_counting_number_that_is_never_cut(): void
    {
        // 2027-01-05: WF + digits (was WF + 6 letters and digits).
        $this->assertSame(['WF000001', 'WF000125', 'WF001250', 'WF999999', 'WF1000000', 'WF123456789012'],
            array_map(OrderNumbers::format(...), [1, 125, 1250, 999999, 1000000, 123456789012]));
        $numbers = array_map(fn () => OrderNumbers::next(), range(1, 50));
        $this->assertSame($numbers, array_values(array_unique($numbers)));
        $sorted = $numbers;
        sort($sorted);
        $this->assertSame($sorted, $numbers, 'They count up.');
        foreach ($numbers as $number) {
            $this->assertMatchesRegularExpression('/^WF\d{6}$/', $number);
        }
    }
}
