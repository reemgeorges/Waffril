<?php

namespace Tests\Feature\Customer;

use App\Models\Admin;
use App\Models\Branch;
use App\Models\Currency;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductOption;
use App\Models\User;
use App\Services\Order\OrderAdminService;
use Illuminate\Support\Str;
use Tests\Support\WaffrliFixtures;

/**
 * 2026-12-25 (customer phase 7) — additive answers the customer app asked
 * for: why a cart has no delivery, how long a deleted account can be
 * restored, and one stable refusal for a cancellation that came too late.
 * The races themselves: CustomerCancellationConcurrencyTest (MySQL).
 */
class Phase7CustomerApiTest extends CustomerTestCase
{
    use WaffrliFixtures;

    private function cart(string $token): array
    {
        $branch = Branch::whereHas('store', fn ($q) => $q->where('slug', 'demo-shami-grill'))->where('name->en', 'Mazzeh branch')->firstOrFail();
        $wrap = Product::where('name->en', 'Chicken shawarma wrap')->firstOrFail();
        $bread = ProductOption::where('product_id', $wrap->id)->where('name->en', 'Saj bread')->firstOrFail();

        return $this->api($token)->postJson('/api/v1/customer/cart/items', ['branch_id' => $branch->id, 'product_id' => $wrap->id, 'quantity' => 2, 'options' => [['id' => $bread->id]]])
            ->assertOk()->json('data.cart');
    }

    private function checkoutCode(string $token, int $cart): string
    {
        return $this->api($token)->withHeaders(['Idempotency-Key' => (string) Str::uuid()])->postJson("/api/v1/customer/carts/{$cart}/checkout")->assertStatus(422)->json('error_code');
    }

    public function test_the_cart_says_why_it_has_no_delivery_with_the_code_checkout_would_answer(): void
    {
        $user = $this->demoCustomer(6);
        $token = $this->loginCustomer($user);
        $cart = $this->cart($token);
        $preview = fn () => $this->api($token)->getJson("/api/v1/customer/carts/{$cart['id']}")->assertOk()->json('data.cart.preview');
        $this->assertSame([true, null], [$cart['preview']['delivery_covered'], $cart['preview']['delivery_unavailable_reason']]);

        // The address exists, but nobody delivers there.
        $user->addresses()->update(['lat' => 35.9, 'lng' => 39.9]);
        $outside = $preview();
        $this->assertSame([false, 'delivery_not_covered'], [$outside['delivery_covered'], $outside['delivery_unavailable_reason']]);
        $this->assertSame('delivery_not_covered', $this->checkoutCode($token, $cart['id']));

        // No address at all: delivery_covered stays false for older apps, the reason tells the two apart.
        $user->addresses()->delete();
        $missing = $preview();
        $this->assertSame([false, 'delivery_address_required'], [$missing['delivery_covered'], $missing['delivery_unavailable_reason']]);
        $this->assertSame('delivery_address_required', $this->checkoutCode($token, $cart['id']));

        // Nothing else in the preview depends on it.
        $this->assertSame(array_diff_key($outside, ['delivery_unavailable_reason' => 0]), array_diff_key($missing, ['delivery_unavailable_reason' => 0]));
        $this->assertSame([$cart['preview']['subtotal'], array_keys($cart['preview'])], [$missing['subtotal'], array_keys($missing)]);
    }

    public function test_the_recovery_period_is_known_before_the_deletion_and_is_the_one_applied(): void
    {
        $user = User::factory()->create(['is_active' => true, 'phone' => '+963944'.random_int(100000, 999999), 'first_name' => 'Lina', 'last_name' => 'Saad']);
        $token = $this->loginCustomer($user);
        $days = $this->api($token)->getJson('/api/v1/customer/me')->assertOk()->json('data.user.recovery_days');
        $this->assertSame(30, $days);

        $this->freezeSecond();
        $answer = $this->api($token)->deleteJson('/api/v1/customer/me')->assertOk();
        $this->assertSame(now()->addDays($days)->toIso8601String(), $answer->json('data.recovery_until'));
        $this->assertStringContainsString((string) $days, $answer->json('data.message'));
    }

    public function test_cancelling_too_late_has_a_stable_code_and_repeating_a_cancellation_is_harmless(): void
    {
        $admin = Admin::factory()->create(['is_active' => true]);
        $admin->assignRole(Admin::SUPER_ADMIN_ROLE);
        $this->usd = Currency::query()->where('code', 'USD')->first();
        $branch = $this->branch($this->store(), $this->city());
        $user = $this->customer();
        $this->fundWallet($user, $branch, '4', $admin);
        $token = $this->loginCustomer($user);
        $cancel = fn (Order $order) => $this->api($token)->postJson("/api/v1/customer/orders/{$order->id}/cancel");

        $order = $this->order($user, $branch, '10', ['wallet' => '4']);
        foreach (['first', 'repeated'] as $attempt) {
            $cancel($order)->assertOk()->assertJsonPath('data.order.status', 'cancelled')->assertJsonPath('data.order.can_cancel', false);
            $this->assertSame(1, $order->fresh()->cancellation()->count(), $attempt);
            $this->assertSame('4.0000', (string) $user->wallets()->firstOrFail()->balance, "{$attempt}: the wallet amount came back exactly once");
        }

        // Same status and text as before; the code is new.
        $accepted = $this->order($user, $branch, '10');
        app(OrderAdminService::class)->accept($accepted, $admin, 20);
        $cancel($accepted)->assertStatus(409)->assertJsonPath('error_code', 'cancel_not_allowed')->assertJsonPath('error', __('messages.customer.cancel_not_allowed'));
        $this->assertSame('accepted', $accepted->fresh()->status->value);

        $closed = $this->order($user, $branch, '10');
        app(OrderAdminService::class)->cancelByAdmin($closed, $admin, ['reason_code' => 'other']);
        $cancel($closed)->assertStatus(409)->assertJsonPath('error_code', 'cancel_not_allowed');
        $this->assertSame('admin', $closed->fresh()->cancellation->cancelled_by);
    }
}
