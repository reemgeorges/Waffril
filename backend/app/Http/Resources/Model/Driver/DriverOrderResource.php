<?php

namespace App\Http\Resources\Model\Driver;

use App\Enums\OrderStatus;
use App\Http\Resources\Basic\BasicResource;
use App\Models\Order;
use App\Services\Driver\DriverDeliveryService;
use App\Services\Driver\RestaurantPaymentService;
use App\Services\Fulfilment\FulfilmentPresenter;
use App\Support\Localization\Label;
use App\Support\Maps\DistanceInfo;
use App\Support\Media\PublicFile;
use App\Support\Money\Denomination;
use App\Support\Money\Money;
use App\Support\Settings\PlatformSettings;
use Brick\Math\BigDecimal;
use Illuminate\Http\Request;

/**
 * WAFFRLI driver API (2026-11-02) — an order as its driver sees it.
 *
 * Customer contact data (name, phone, full address details) is included
 * ONLY while the delivery is active (assigned / picked up). Historical
 * orders keep only what the driver needs for their own records: no
 * customer name or phone, no address details.
 *
 * Amounts are read-only snapshots in the order's frozen currency; nothing
 * here can change them.
 */
class DriverOrderResource extends BasicResource
{
    public function toArray(Request $request): array
    {
        /** @var Order $order */
        $order = $this->resource;
        $active = in_array($order->status, OrderStatus::onTheRoadCases(), true);
        $currency = $order->currency;
        // Stored units (old SYP) → displayed denomination (new SYP), once.
        $format = fn ($amount) => Denomination::presentString(Money::roundTo((string) $amount, $currency->decimals), $currency);
        $address = (array) $order->delivery_address;

        return [
            'id' => $order->id,
            'order_number' => $order->order_number,
            'status' => $order->status->value,
            'status_label' => $order->status->publicLabel(),
            'type' => $order->type,
            'type_label' => Label::of('order_type', $order->type),
            'scheduled_for' => $order->scheduled_for?->toIso8601String(),
            'store' => [
                'id' => $order->branch?->storeOfRecord?->id,
                'name' => $order->branch?->storeOfRecord?->name,
                // 2026-12-31: as in the Customer API; null without a picture.
                'logo_url' => PublicFile::url($order->branch?->storeOfRecord?->logo),
                'logo_thumb_url' => PublicFile::url($order->branch?->storeOfRecord?->logo_thumb),
            ],
            'branch' => [
                'id' => $order->branch?->id,
                'name' => $order->branch?->name,
                'address' => $order->branch?->address,
                'phone' => $active ? $order->branch?->phone : null,
                'lat' => $order->branch ? (float) $order->branch->lat : null,
                'lng' => $order->branch ? (float) $order->branch->lng : null,
                // 2026-12-17: driver's last position → branch, straight line (null when not recent or no longer needed).
                'driver_distance' => $active && $order->status->value === 'assigned' ? DistanceInfo::driverTo($request->user('driver') ?? $order->driver, $order->branch?->lat, $order->branch?->lng) : null,
            ],
            'delivery' => [
                'city' => $order->city?->name,
                'area' => $order->deliveryArea?->name,
                // 2026-12-23: the area/street line is optional (null when the customer gave none).
                'address' => $active ? (filled($address['line'] ?? null) ? $address['line'] : null) : null,
                'address_details' => $active ? ($address['details'] ?? null) : null,
                'address_label' => $active ? ($address['label'] ?? null) : null,
                'lat' => $active ? (float) $order->delivery_lat : null,
                'lng' => $active ? (float) $order->delivery_lng : null,
                'distance_km' => (float) $order->delivery_distance_km,
                // 2026-12-17: what distance_km measures (unchanged meaning); road distances come from /orders/{order}/route.
                'distance_kind' => 'store_to_customer',
                'distance_basis' => DistanceInfo::basis($order->distance_method),
                'instructions' => $active ? $order->customer_notes : null,
            ],
            'customer' => $active ? [
                'name' => $order->user?->fullName(),
                'phone' => $order->user?->phone,
            ] : null,
            'items' => $order->items->map(fn ($item) => [
                'name' => $item->product_name[app()->getLocale()] ?? collect($item->product_name)->first(),
                'quantity' => $item->quantity,
                // 2026-12-31: the product's (or package's) current picture, to check the bag; null without one.
                'image_url' => PublicFile::url(($item->isPackage() ? $item->package : $item->product)?->image),
                'image_thumb_url' => PublicFile::url(($item->isPackage() ? $item->package : $item->product)?->image_thumb),
                'notes' => $item->notes,
                'options' => $item->options->map(fn ($option) => [
                    'group' => $option->group_name[app()->getLocale()] ?? collect($option->group_name)->first(),
                    'option' => $option->option_name[app()->getLocale()] ?? collect($option->option_name)->first(),
                    'quantity' => $option->quantity,
                ])->values(),
                // 2026-12-23 (additive): what a package line contains, to check at pickup (null for products).
                'package_contents' => $item->isPackage() ? collect($item->package_snapshot['contents'] ?? [])->map(fn ($c) => [
                    'name' => is_array($c['name'] ?? null) ? ($c['name'][app()->getLocale()] ?? collect($c['name'])->first()) : ($c['name'] ?? null),
                    'quantity' => (int) ($c['quantity'] ?? 1) * (int) $item->quantity,
                    // 2026-12-31: a free item of the package, as recorded at checkout.
                    'is_free' => (bool) ($c['is_free'] ?? false),
                    'options' => collect($c['options'] ?? [])->map(fn ($o) => is_array($o['name'] ?? null) ? ($o['name'][app()->getLocale()] ?? collect($o['name'])->first()) : ($o['name'] ?? null))->values(),
                ])->values() : null,
            ])->values(),
            'payment' => [
                'currency' => Denomination::currencyPayload($currency),
                'order_total' => $format($order->total),
                // 2026-12-31: what the customer pays for delivery, already part of order_total. NOT the driver's
                // earnings: those are counted per trip (DriverTripResource `earnings`).
                'delivery_fee' => $format($order->delivery_fee),
                'prepaid_amount' => $format(DriverDeliveryService::prepaid($order)),
                'cash_to_collect' => $format(DriverDeliveryService::cashDue($order)),
                // 2026-12-23: what the driver pays the restaurant at pickup (null on orders placed before
                // the restaurant split existed), and whether that payment was confirmed.
                'restaurant_payable' => $order->restaurant_payable_amount !== null ? $format($order->restaurant_payable_amount) : null,
                'restaurant_payment' => RestaurantPaymentService::present($order),
                'cash_collected' => $format($order->payments
                    ->filter(fn ($p) => $p->method?->kind === 'cash' && $p->collected_by_driver_id === $order->driver_id)
                    ->reduce(fn ($carry, $p) => $carry->plus((string) $p->collected_amount), BigDecimal::zero())),
            ],
            'timeline' => [
                'created_at' => $order->created_at?->toIso8601String(),
                'accepted_at' => $order->accepted_at?->toIso8601String(),
                'assigned_at' => $order->assigned_at?->toIso8601String(),
                'picked_up_at' => $order->picked_up_at?->toIso8601String(),
                'driver_arrived_at' => $order->driver_arrived_at?->toIso8601String(),
                'delivered_at' => $order->delivered_at?->toIso8601String(),
            ],
            // 2026-12-26 (phase 6, additive): preparation at the store, for the assigned driver
            // (null for orders approved before it existed).
            'preparation' => FulfilmentPresenter::forDriver($order, (bool) PlatformSettings::get('fulfilment.pickup_requires_ready')),
            'has_delivery_photo' => (bool) $order->delivery_photo_path,
            'allowed_actions' => array_values(array_filter([
                $order->status === OrderStatus::Assigned ? 'pickup' : null,
                // 2026-12-26: before pickup, once per assignment; not the customer-side 'arrived'.
                $order->status === OrderStatus::Assigned && $order->fulfilment !== null && $order->fulfilment->store_arrived_at === null ? 'arrived_at_store' : null,
                // 2026-12-20: 'arrived' once picked up; 'deliver' stays offered after pickup
                // (drivers on older app versions deliver straight from picked_up).
                $order->status === OrderStatus::PickedUp ? 'arrived' : null,
                $order->status->isAfterPickup() ? 'deliver' : null,
                $active ? 'report_problem' : null,
            ])),
        ];
    }
}
