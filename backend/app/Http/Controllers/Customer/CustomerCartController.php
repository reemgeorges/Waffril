<?php

namespace App\Http\Controllers\Customer;

use App\Exceptions\BusinessRuleException;
use App\Models\Order;
use App\Models\ProductOption;
use App\Services\Currency\CurrencyPolicy;
use App\Services\Customer\CartService;
use App\Services\Customer\CustomerOrderService;
use App\Services\Order\CheckoutService;
use App\Support\Money\Denomination;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** WAFFRLI customer API (2026-11-03) — carts (one per branch) and checkout. */
class CustomerCartController extends CustomerController
{
    public function __construct(protected CartService $carts) {}

    public function index(Request $request)
    {
        return $this->respond(fn () => ['carts' => $this->carts->carts($this->customer($request))]);
    }

    public function show(Request $request, string $cart)
    {
        return $this->respond(function () use ($request, $cart) {
            $user = $this->customer($request);

            return ['cart' => $this->carts->present($user, $this->carts->cart($user, $cart))];
        });
    }

    public function addItem(Request $request)
    {
        return $this->respond(function () use ($request) {
            $data = $request->validate([
                'branch_id' => ['required', 'integer'],
                'product_id' => ['required', 'integer'],
                'quantity' => ['required', 'integer', 'between:1,99'],
                // A size limit for the request; how many add-ons are chosen is not limited.
                'options' => ['nullable', 'array', 'max:200'],
                'options.*.id' => ['required', 'integer'],
                // 2026-12-24 (phase 5): one rule with the dashboard — up to ProductOption::MAX_QUANTITY (50) here,
                // and each option's own max_quantity at pricing/checkout (OrderPricingService::resolveOptions).
                // 2027-01-06: not needed for add-ons; any accepted number counts as 1 for them.
                'options.*.quantity' => ['nullable', 'integer', 'between:1,'.ProductOption::MAX_QUANTITY],
                'notes' => ['nullable', 'string', 'max:255'],
            ]);
            $options = collect($data['options'] ?? [])->mapWithKeys(fn ($o) => [(int) $o['id'] => (int) ($o['quantity'] ?? 1)])->all();

            return ['message' => __('messages.customer.cart_updated'), 'cart' => $this->carts->addItem($this->customer($request), (int) $data['branch_id'], (int) $data['product_id'], (int) $data['quantity'], $options, $data['notes'] ?? null)];
        });
    }

    public function updateItem(Request $request, string $item)
    {
        return $this->respond(function () use ($request, $item) {
            $data = $request->validate(['quantity' => ['required', 'integer', 'between:0,99'], 'notes' => ['nullable', 'string', 'max:255']]);

            return ['message' => __('messages.customer.cart_updated'), 'cart' => $this->carts->updateItem($this->customer($request), $item, (int) $data['quantity'], $data['notes'] ?? null)];
        });
    }

    /** 2026-12-23: add a store package (bundle) to the branch's cart. */
    public function addPackage(Request $request)
    {
        return $this->respond(function () use ($request) {
            $data = $request->validate([
                'branch_id' => ['required', 'integer'],
                'package_id' => ['required', 'integer'],
                'quantity' => ['required', 'integer', 'between:1,99'],
                'notes' => ['nullable', 'string', 'max:255'],
            ]);

            return ['message' => __('messages.customer.cart_updated'), 'cart' => $this->carts->addPackage($this->customer($request), (int) $data['branch_id'], (int) $data['package_id'], (int) $data['quantity'], $data['notes'] ?? null)];
        });
    }

    public function updatePackage(Request $request, string $line)
    {
        return $this->respond(function () use ($request, $line) {
            $data = $request->validate(['quantity' => ['required', 'integer', 'between:0,99'], 'notes' => ['nullable', 'string', 'max:255']]);

            return ['message' => __('messages.customer.cart_updated'), 'cart' => $this->carts->updatePackage($this->customer($request), $line, (int) $data['quantity'], $data['notes'] ?? null)];
        });
    }

    public function removePackage(Request $request, string $line)
    {
        return $this->respond(fn () => ['message' => __('messages.customer.cart_updated'), 'cart' => $this->carts->updatePackage($this->customer($request), $line, 0, null)]);
    }

    public function removeItem(Request $request, string $item)
    {
        return $this->respond(fn () => ['message' => __('messages.customer.cart_updated'), 'cart' => $this->carts->updateItem($this->customer($request), $item, 0, null)]);
    }

    public function clear(Request $request, string $cart)
    {
        return $this->respond(function () use ($request, $cart) {
            $this->carts->clear($this->customer($request), $cart);

            return ['message' => __('messages.customer.cart_cleared')];
        });
    }

    /** Idempotent: send the same `Idempotency-Key` header (or checkout_key) to safely retry. */
    public function checkout(Request $request, string $cart)
    {
        return $this->respond(function () use ($request, $cart) {
            $data = $request->validate([
                'checkout_key' => ['nullable', 'uuid'],
                // 2027-01-02: absent = delivery, as before. `pickup` needs no address; pickup_branch_id
                // (optional) is the branch the customer confirmed, refused when the cart is another branch's.
                'fulfillment_method' => ['nullable', 'string', Rule::in([Order::METHOD_DELIVERY, Order::METHOD_PICKUP])],
                'pickup_branch_id' => ['nullable', 'integer'],
                'address_id' => ['nullable', 'integer'],
                'currency_id' => ['nullable', 'integer'],
                'wallet_amount' => ['nullable', 'string', 'regex:/^(max|\d{1,14}(\.\d{1,4})?)$/'],
                'use_free_delivery' => ['nullable', 'boolean'],
                'scheduled_for' => ['nullable', 'date'],
                'notes' => ['nullable', 'string', 'max:500'],
                // 2026-12-23: optional — the total the app showed (displayed denomination); 409 if prices changed.
                'expected_total' => ['nullable', 'string', 'regex:/^\d{1,14}(\.\d{1,4})?$/'],
            ]);
            $key = $request->header('Idempotency-Key') ?: ($data['checkout_key'] ?? null);
            if (! $key || ! preg_match('/^[0-9a-fA-F-]{36}$/', $key)) {
                throw new BusinessRuleException(__('validation.required', ['attribute' => 'Idempotency-Key (uuid)']), 422);
            }
            $user = $this->customer($request);
            // wallet_amount is typed in the DISPLAYED denomination (new SYP, up
            // to 2 decimals); the services work in stored units (old SYP).
            if (isset($data['wallet_amount']) && $data['wallet_amount'] !== 'max' && $data['wallet_amount'] !== '') {
                $currency = CurrencyPolicy::paymentCurrency($user, isset($data['currency_id']) ? (int) $data['currency_id'] : null);
                $stored = Denomination::toStored($data['wallet_amount'], $currency);
                if ($stored === null) {
                    throw new BusinessRuleException(__('validation.decimal', ['attribute' => 'wallet_amount', 'decimal' => Denomination::decimals($currency)]), 422);
                }
                $data['wallet_amount'] = (string) $stored;
            }
            $result = app(CheckoutService::class)->checkoutCart($user, $cart, ['checkout_key' => strtolower($key)] + $data);

            return [
                'message' => __('messages.customer.order_placed'),
                'replayed' => $result['replayed'],
                'order' => app(CustomerOrderService::class)->present($result['order']->load(CustomerOrderService::WITH)),
            ];
        });
    }
}
