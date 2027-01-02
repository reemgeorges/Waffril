<?php

namespace Tests\Feature\Customer;

use App\Models\Admin;
use App\Models\Branch;
use App\Models\Order;
use App\Models\PlusPlan;
use App\Models\PlusRequest;
use App\Models\Product;
use App\Models\ProductOption;
use App\Services\Order\OrderNumbers;
use App\Services\Plus\PlusService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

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

    public function test_order_numbers_are_wf_and_random_digits_that_grow_when_they_run_short(): void
    {
        // 2027-01-06: random (was a counting number for one day; before that WF + 6 letters and digits).
        $numbers = array_map(fn () => app(OrderNumbers::class)->candidate(0), range(1, 60));
        foreach ($numbers as $number) {
            $this->assertMatchesRegularExpression('/^WF[1-9]\d{5}$/', $number);
        }
        $digits = array_map(fn ($number) => (int) substr($number, 2), $numbers);
        $sorted = $digits;
        sort($sorted);
        $this->assertNotSame($sorted, $digits, 'They do not count up.');
        $this->assertGreaterThan(100000, max($digits) - min($digits), 'Spread over the whole range.');

        // More digits after several failed tries, within the 20 characters of the column.
        $this->assertSame([6, 6, 7, 8, 10], array_map(fn (int $attempt) => strlen((string) app(OrderNumbers::class)->candidate($attempt)) - 2, [0, 3, 4, 8, OrderNumbers::ATTEMPTS - 1]));
    }

    public function test_a_taken_reference_is_never_given_again_and_old_ones_stay(): void
    {
        $orders = Order::query()->orderBy('id')->limit(3)->get();
        foreach (['WF583921', 'WF000125', 'WF7K3QXM'] as $i => $number) {
            $orders[$i]->forceFill(['order_number' => $number])->save();
        }
        // Draws the taken digits for every six-digit try, then another length.
        $fixed = new class extends OrderNumbers
        {
            protected function digits(int $length): string
            {
                return substr('5839210000', 0, $length);
            }
        };
        $this->assertNull($fixed->candidate(0));
        $this->assertSame('WF5839210', $fixed->candidate(OrderNumbers::ATTEMPTS - 16));

        $this->app->instance(OrderNumbers::class, $fixed);
        $token = $this->loginCustomer($this->demoCustomer(6));
        $branch = Branch::whereHas('store', fn ($q) => $q->where('slug', 'demo-shami-grill'))->where('name->en', 'Mazzeh branch')->firstOrFail();
        $wrap = Product::where('name->en', 'Chicken shawarma wrap')->firstOrFail();
        $bread = ProductOption::where('product_id', $wrap->id)->where('name->en', 'Saj bread')->firstOrFail();
        $cart = $this->api($token)->postJson('/api/v1/customer/cart/items', ['branch_id' => $branch->id, 'product_id' => $wrap->id, 'quantity' => 1, 'options' => [['id' => $bread->id]]])->assertOk()->json('data.cart.id');
        $placed = $this->api($token)->withHeaders(['Idempotency-Key' => (string) Str::uuid()])->postJson("/api/v1/customer/carts/{$cart}/checkout")->assertOk()->json('data.order');
        $this->assertSame('WF5839210', $placed['order_number']);
        $this->assertSame(['WF583921', 'WF000125', 'WF7K3QXM'], $orders->map(fn ($order) => $order->fresh()->order_number)->all());
    }
}
