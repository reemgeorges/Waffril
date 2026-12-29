<?php

namespace App\Services\Order;

use App\Enums\OrderStatus;
use App\Events\Orders\OrderPlaced;
use App\Exceptions\BusinessRuleException;
use App\Models\Branch;
use App\Models\Cart;
use App\Models\Currency;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemOption;
use App\Models\OrderPayment;
use App\Models\OrderStatusHistory;
use App\Models\PaymentMethod;
use App\Models\PlusCycle;
use App\Models\User;
use App\Models\UserAddress;
use App\Models\Wallet;
use App\Services\Catalog\BranchHoursService;
use App\Services\Currency\CurrencyPolicy;
use App\Services\Customer\CustomerOrderBlockService;
use App\Services\Plus\PlusService;
use App\Services\Wallet\WalletLedger;
use App\Support\Money\Denomination;
use App\Support\Money\Money;
use App\Support\Settings\PlatformSettings;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * WAFFRLI (2026-11-03) — checkout: turns a cart (or, for demo seeding, an
 * explicit line list) into an immutable order.
 *
 * Guarantees:
 *  - Idempotent: the client's checkout key is the order's
 *    client_request_id (UNIQUE per customer). Replaying a key returns the
 *    original order instead of creating a second one.
 *  - Serialized: the cart row, the PLUS cycle row and the wallet row are
 *    locked inside ONE transaction; wallet debit and free-delivery
 *    consumption are atomic and can never be spent twice.
 *  - Everything is re-validated and re-priced on the server
 *    (OrderPricingService); client totals are never trusted.
 *  - Every customer-visible value is snapshotted (names, options, prices,
 *    address, rate, distance, currency). Cash is collected in the order
 *    currency frozen here.
 */
class CheckoutService
{
    public function __construct(
        protected OrderPricingService $pricing,
        protected WalletLedger $ledger,
        protected PlusService $plus,
        protected BranchHoursService $hours,
    ) {}

    /**
     * @param  array{checkout_key: string, address_id?: ?int, currency_id?: ?int, wallet_amount?: string|null, use_free_delivery?: bool, scheduled_for?: ?string, notes?: ?string, fulfillment_method?: ?string, pickup_branch_id?: ?int}  $data
     * @return array{order: Order, replayed: bool}
     */
    public function checkoutCart(User $user, int|string $cartId, array $data): array
    {
        $existing = $this->existing($user, $data['checkout_key']);
        if ($existing) {
            return ['order' => $existing, 'replayed' => true];
        }

        return DB::transaction(function () use ($user, $cartId, $data) {
            $cart = Cart::query()->whereKey($cartId)->where('user_id', $user->id)->lockForUpdate()->first();
            if (! $cart) {
                // A concurrent request with the same key may have consumed the cart.
                $existing = $this->existing($user, $data['checkout_key']);
                if ($existing) {
                    return ['order' => $existing, 'replayed' => true];
                }
                throw new BusinessRuleException(__('messages.customer.not_found'), 404);
            }

            $lines = $cart->items()->with('options')->get()->map(fn ($item) => [
                'branch_product_id' => $item->branch_product_id,
                'quantity' => $item->quantity,
                'options' => $item->options->mapWithKeys(fn ($o) => [$o->id => (int) $o->pivot->quantity])->all(),
                'notes' => $item->notes,
            ])->all();
            // 2026-12-23: package lines after the product lines (same order as the cart preview).
            foreach ($cart->packages()->orderBy('id')->get() as $package) {
                $lines[] = ['store_package_id' => $package->store_package_id, 'quantity' => $package->quantity, 'notes' => $package->notes];
            }

            $order = $this->placeOrder($user, Branch::query()->findOrFail($cart->branch_id), $lines, $data);
            $cart->items()->delete();
            $cart->packages()->delete();
            $cart->delete();

            return ['order' => $order, 'replayed' => false];
        });
    }

    /**
     * Core order placement (also used by the demo seeder). Must run inside a transaction.
     *
     * @param  list<array{branch_product_id: int, quantity: int, options?: array, notes?: ?string}>  $lines
     */
    public function placeOrder(User $user, Branch $branch, array $lines, array $data): Order
    {
        if (! PlatformSettings::get('orders.accepting_new')) {
            throw new BusinessRuleException(PlatformSettings::text('maintenance.message') ?? __('messages.customer.ordering_paused'), 409, errorCode: 'ordering_paused');
        }

        // 2026-12-20: a customer blocked from ordering (by account or phone) places no new order.
        app(CustomerOrderBlockService::class)->assertMayOrder($user);

        // Serialize with a default-currency switch (CurrencyRedenominationService
        // locks the currencies FOR UPDATE): an order is priced either fully
        // before or fully after the catalog conversion, never in between.
        Currency::query()->default()->sharedLock()->first();

        // 2027-01-02: clients that send no method order a delivery, as before.
        $pickup = ($data['fulfillment_method'] ?? null) === Order::METHOD_PICKUP;
        $this->assertOffered($branch, $pickup, $data['pickup_branch_id'] ?? null);
        // Self-pickup needs no address. The catalog city rule stays: a customer whose address is
        // in another city cannot order from this branch either way.
        $address = $pickup ? $user->addresses()->where('is_default', true)->first() : $this->address($user, $data['address_id'] ?? null);
        if (($address !== null && $address->city_id !== $branch->city_id) || ! $branch->is_active || ! $branch->store?->is_active) {
            throw new BusinessRuleException(__('messages.customer.not_in_your_city'), 422, errorCode: 'not_in_your_city');
        }

        $currency = $this->currency($user, $data['currency_id'] ?? null);
        $scheduledFor = $this->validateTiming($branch, $data['scheduled_for'] ?? null);

        // Serialize everything that can be consumed: the member's active cycle.
        PlusCycle::query()->where('user_id', $user->id)->where('status', PlusCycle::STATUS_ACTIVE)->lockForUpdate()->get();

        // PLUS (2026-11-12): like the cart preview, a free delivery is used by
        // default when one is available; an explicit false keeps it off.
        $priced = $this->pricing->price($user, $branch, $lines, $currency, $pickup ? null : $address, ! $pickup && (bool) ($data['use_free_delivery'] ?? true), pickup: $pickup);
        if (! $pickup && ! $priced['delivery_covered']) {
            throw new BusinessRuleException(__('messages.customer.delivery_not_covered'), 422, errorCode: 'delivery_not_covered');
        }
        if (! $priced['meets_min_order']) {
            throw new BusinessRuleException(__('messages.customer.below_min_order', ['amount' => Denomination::presentString($priced['min_order_amount'], $currency).' '.$currency->code]), 422, errorCode: 'below_min_order');
        }
        // 2026-12-23: cart revalidation — prices follow live store exchange rates; when the app
        // sends the total it showed (expected_total, displayed denomination) and the server's
        // total differs, nothing is ordered and the customer reviews the cart again.
        if (isset($data['expected_total']) && $data['expected_total'] !== null && $data['expected_total'] !== '') {
            $expected = Denomination::toStored((string) $data['expected_total'], $currency);
            if ($expected === null || ! $expected->isEqualTo($priced['total'])) {
                throw new BusinessRuleException(__('messages.customer.price_changed', [
                    'total' => Denomination::presentString($priced['total'], $currency).' '.$currency->code,
                ]), 409, errorCode: 'price_changed');
            }
        }

        if ($priced['free_delivery_applied'] && ! $this->plus->consumeFreeDelivery($priced['plus_cycle'])) {
            throw new BusinessRuleException(__('messages.customer.plus_request_invalid'), 409, errorCode: 'plus_benefit_unavailable');
        }

        $total = $priced['total'];
        $walletAmount = $this->walletAmount($user, $currency, $data['wallet_amount'] ?? null, $total);

        $order = $this->createOrderRow($user, $branch, $pickup ? null : $address, $currency, $priced, $scheduledFor, $data);

        if ($pickup) {
            app(PickupService::class)->open($order);
        }

        foreach ($priced['items'] as $item) {
            $options = $item['options'];
            unset($item['options']);
            $orderItem = OrderItem::create(array_map(fn ($v) => $v instanceof BigDecimal ? Money::toStorage($v) : $v, $item) + ['order_id' => $order->id]);
            foreach ($options as $option) {
                OrderItemOption::create($option + ['order_item_id' => $orderItem->id]);
            }
        }

        OrderStatusHistory::create([
            'order_id' => $order->id, 'from_status' => null, 'to_status' => OrderStatus::Pending->value,
            'actor_type' => 'customer', 'actor_id' => $user->id, 'note' => $data['history_note'] ?? null,
        ]);

        if ($walletAmount->isGreaterThan(0)) {
            $payment = OrderPayment::create([
                'order_id' => $order->id, 'payment_method_id' => $this->method(PaymentMethod::CODE_WALLET),
                'currency_id' => $currency->id, 'amount' => Money::toStorage($walletAmount), 'status' => OrderPayment::STATUS_PENDING,
            ]);
            $this->ledger->debitForPayment($payment);
            OrderPayment::query()->whereKey($payment->id)->update(['status' => OrderPayment::STATUS_PAID, 'collected_amount' => Money::toStorage($walletAmount), 'paid_at' => now()]);
        }
        $cash = $total->minus($walletAmount);
        if ($cash->isGreaterThan(0)) {
            OrderPayment::create([
                'order_id' => $order->id, 'payment_method_id' => $this->method(PaymentMethod::CODE_CASH),
                'currency_id' => $currency->id, 'amount' => Money::toStorage($cash), 'status' => OrderPayment::STATUS_PENDING,
            ]);
        }

        DB::afterCommit(fn () => event(new OrderPlaced($order->id)));

        return $order->fresh(['items.options', 'payments.method', 'currency', 'branch.store']);
    }

    /** The branch must offer the chosen method now; the customer confirms the branch they will go to. */
    protected function assertOffered(Branch $branch, bool $pickup, ?int $confirmedBranchId): void
    {
        if (! in_array($pickup ? Order::METHOD_PICKUP : Order::METHOD_DELIVERY, PickupService::methods($branch), true)) {
            throw $pickup
                ? new BusinessRuleException(__('messages.customer.pickup_not_offered'), 422, errorCode: 'pickup_not_offered')
                : new BusinessRuleException(__('messages.customer.delivery_not_offered'), 422, errorCode: 'delivery_not_offered');
        }
        if ($pickup && $confirmedBranchId !== null && $confirmedBranchId !== (int) $branch->id) {
            throw new BusinessRuleException(__('messages.customer.pickup_branch_mismatch'), 422, errorCode: 'pickup_branch_mismatch');
        }
    }

    /** @param ?UserAddress $address null = self-pickup: the branch's own address is snapshotted instead */
    protected function createOrderRow(User $user, Branch $branch, ?UserAddress $address, Currency $currency, array $priced, ?Carbon $scheduledFor, array $data): Order
    {
        $attributes = [
            'user_id' => $user->id,
            'client_request_id' => $data['checkout_key'],
            'branch_id' => $branch->id,
            'city_id' => $branch->city_id,
            'fulfillment_method' => $address === null ? Order::METHOD_PICKUP : Order::METHOD_DELIVERY,
            'delivery_area_id' => $priced['quote']?->deliveryAreaId,
            'delivery_fee_rule_id' => $priced['quote']?->deliveryFeeRuleId,
            'user_address_id' => $address?->id,
            'delivery_address' => $address === null ? ['pickup' => true, 'line' => $branch->getTranslations('address')] : ['label' => $address->label, 'line' => $address->address_line, 'details' => $address->details],
            'delivery_lat' => $address?->lat, 'delivery_lng' => $address?->lng,
            'delivery_distance_km' => round($priced['quote']->distanceKm ?? 0, 3), 'distance_method' => $priced['quote']->distanceMethod ?? 'none',
            'type' => $scheduledFor ? Order::TYPE_SCHEDULED : Order::TYPE_IMMEDIATE,
            'scheduled_for' => $scheduledFor,
            'status' => OrderStatus::Pending->value,
            'base_currency_id' => $priced['default_currency']->id, 'currency_id' => $currency->id, 'exchange_rate' => $priced['exchange_rate'],
            'subtotal' => Money::toStorage($priced['subtotal']),
            'offer_discount_total' => Money::toStorage($priced['offer_discount_total']),
            'plus_discount_amount' => Money::toStorage($priced['plus_discount_amount']),
            'plus_discount_percent' => $priced['plus_discount_percent'],
            'delivery_fee_original' => Money::toStorage($priced['delivery_fee_original']),
            'delivery_fee' => Money::toStorage($priced['delivery_fee']),
            'plus_delivery_discount_percent' => $priced['plus_delivery_discount_percent'],
            'plus_delivery_discount_amount' => Money::toStorage($priced['plus_delivery_discount_amount']),
            'total' => Money::toStorage($priced['total']),
            // 2026-12-23: immutable restaurant split snapshot (internal; never shown to customers).
            'restaurant_discount_percent' => $priced['restaurant']['percent'],
            'restaurant_discount_base' => Money::toStorage($priced['restaurant']['base']),
            'restaurant_discount_amount' => Money::toStorage($priced['restaurant']['discount']),
            'restaurant_payable_amount' => Money::toStorage($priced['restaurant']['payable']),
            'platform_retained_discount_amount' => Money::toStorage($priced['restaurant']['platform_retained']),
            'platform_subsidy_amount' => Money::toStorage($priced['restaurant']['platform_subsidy']),
            'platform_subsidy_reason' => $priced['restaurant']['subsidy_reason'],
            'restaurant_funded_offer_amount' => Money::toStorage($priced['restaurant']['restaurant_funded_offers']),
            'platform_funded_offer_amount' => Money::toStorage($priced['restaurant']['platform_funded_offers']),
            'restaurant_terms_basis' => $priced['restaurant']['basis'],
            // The cycle that granted any PLUS benefit on this order.
            'plus_cycle_id' => ($priced['free_delivery_applied'] || $priced['plus_cycle_discount']
                || ! $priced['plus_discount_amount']->isZero() || ! $priced['plus_delivery_discount_amount']->isZero())
                ? $priced['plus_cycle']->id : null,
            'plus_cycle_discount_id' => $priced['plus_cycle_discount']?->id,
            'free_delivery_applied' => $priced['free_delivery_applied'],
            'customer_notes' => $data['notes'] ?? null,
        ];

        for ($attempt = 0; $attempt < 5; $attempt++) {
            try {
                return Order::create($attributes + ['order_number' => $data['order_number'] ?? self::orderNumber()]);
            } catch (QueryException $e) {
                // SQLite names the column, MySQL the unique index (uq_orders_number):
                // was the column only, so a collision on MySQL failed the checkout.
                // 2026-12-23: only the driver's own message is inspected — the echoed SQL always
                // contains "order_number", which turned any other database error into a retry
                // and finally a misleading "checkout conflict".
                $message = strtolower(strstr($e->getMessage(), '(Connection:', true) ?: $e->getMessage());
                if (isset($data['order_number']) || ! (str_contains($message, 'orders.order_number') || str_contains($message, 'uq_orders_number'))) {
                    throw $e;
                }
            }
        }
        throw new BusinessRuleException(__('messages.customer.checkout_conflict'), 409, errorCode: 'checkout_conflict');
    }

    /** Characters of the random part: no 0/O, 1/I/L, so it can be read out on the phone. */
    public const ORDER_NUMBER_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public static function orderNumber(): string
    {
        // 2026-11-20: short public reference, 8 chars: WF + 6 random from an
        // unambiguous alphabet (31^6 ≈ 887 million), e.g. WF7K3QXM. Was
        // WF + YYMMDD + 4 (12 chars). Uniqueness: unique index + retries in
        // createOrderRow(). Existing references and numeric ids are unchanged.
        $random = '';
        for ($i = 0; $i < 6; $i++) {
            $random .= self::ORDER_NUMBER_ALPHABET[random_int(0, strlen(self::ORDER_NUMBER_ALPHABET) - 1)];
        }

        return 'WF'.$random;
    }

    protected function existing(User $user, string $key): ?Order
    {
        return Order::query()->where('user_id', $user->id)->where('client_request_id', $key)->first()?->load(['items.options', 'payments.method', 'currency', 'branch.store']);
    }

    protected function address(User $user, ?int $addressId): UserAddress
    {
        $address = $addressId
            ? $user->addresses()->whereKey($addressId)->first()
            : $user->addresses()->where('is_default', true)->first();
        if (! $address) {
            throw new BusinessRuleException(__('messages.customer.no_delivery_address'), 422, errorCode: 'delivery_address_required');
        }

        return $address;
    }

    /**
     * Payment currency: requested, else the display currency, else the
     * default, limited to the currencies offered to customers
     * (CurrencyPolicy: the default only at launch). Frozen on the order.
     */
    protected function currency(User $user, ?int $currencyId): Currency
    {
        return CurrencyPolicy::paymentCurrency($user, $currencyId);
    }

    protected function validateTiming(Branch $branch, ?string $scheduledFor): ?Carbon
    {
        if ($scheduledFor === null) {
            if (! $branch->is_accepting_orders) {
                throw new BusinessRuleException(__('messages.customer.branch_not_accepting'), 422, errorCode: 'store_not_accepting');
            }
            if (! $this->hours->isOpenAt($branch, now())) {
                throw new BusinessRuleException(__('messages.customer.branch_closed'), 422, errorCode: 'store_closed');
            }

            return null;
        }

        $at = Carbon::parse($scheduledFor)->utc();
        $from = now()->addMinutes((int) PlatformSettings::get('orders.scheduled_min_lead_minutes'));
        $to = now()->addDays((int) PlatformSettings::get('orders.scheduled_max_days_ahead'));
        if ($at->lt($from) || $at->gt($to)) {
            throw new BusinessRuleException(__('messages.customer.schedule_invalid', ['from' => $from->toIso8601String(), 'to' => $to->toIso8601String()]), 422);
        }
        if (! $this->hours->isOpenAt($branch, $at)) {
            throw new BusinessRuleException(__('messages.customer.branch_closed'), 422, errorCode: 'store_closed');
        }

        return $at;
    }

    /** Wallet part in the ORDER currency only (wallets are never converted). */
    protected function walletAmount(User $user, Currency $currency, ?string $requested, BigDecimal $total): BigDecimal
    {
        if ($requested === null || $requested === '' || ($requested !== 'max' && BigDecimal::of($requested)->isZero())) {
            return BigDecimal::zero();
        }
        // $requested is in STORED units (old SYP). The customer API converts
        // the typed new-SYP amount once, in CustomerCartController::checkout.
        $decimals = (int) $currency->decimals;
        if ($requested !== 'max' && ! BigDecimal::of($requested)->isEqualTo(Money::roundTo($requested, $decimals))) {
            // A fraction of the smallest stored unit would leave uncollectable cash.
            throw new BusinessRuleException(__('validation.decimal', ['attribute' => 'wallet_amount', 'decimal' => Denomination::decimals($currency)]), 422);
        }
        $amount = $requested === 'max'
            // Whole stored units of the order currency only, so the cash part stays collectable.
            ? BigDecimal::of((string) (Wallet::query()->where('user_id', $user->id)->where('currency_id', $currency->id)->value('balance') ?? '0'))->toScale($decimals, RoundingMode::FLOOR)
            : BigDecimal::of($requested);
        $amount = $amount->isGreaterThan($total) ? $total : $amount;
        if ($amount->isZero()) {
            return BigDecimal::zero();
        }
        $balance = BigDecimal::of((string) (Wallet::query()->where('user_id', $user->id)->where('currency_id', $currency->id)->lockForUpdate()->value('balance') ?? '0'));
        if ($amount->isGreaterThan($balance)) {
            throw new BusinessRuleException(__('messages.customer.wallet_insufficient', ['currency' => $currency->code, 'balance' => Denomination::presentString(Money::roundTo($balance, $currency->decimals), $currency)]), 422);
        }

        return Money::roundTo($amount, 4);
    }

    protected function method(string $code): int
    {
        return (int) PaymentMethod::query()->where('code', $code)->where('is_active', true)->valueOrFail('id');
    }
}
