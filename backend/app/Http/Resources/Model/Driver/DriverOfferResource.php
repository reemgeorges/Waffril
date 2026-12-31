<?php

namespace App\Http\Resources\Model\Driver;

use App\Enums\DeliveryOfferStatus;
use App\Models\DeliveryOffer;
use App\Services\Driver\DriverDeliveryService;
use App\Services\Fulfilment\FulfilmentPresenter;
use App\Support\Localization\Label;
use App\Support\Maps\DistanceInfo;
use App\Support\Media\PublicFile;
use App\Support\Money\Denomination;
use App\Support\Money\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * WAFFRLI dispatch B2 (2026-11-10) — a delivery offer as the offered
 * driver sees it, in the REST API and in the Reverb `offer.*` events.
 *
 * Deliberately limited: the store, the pickup branch, the delivery CITY
 * and AREA, the distance, an item count and the cash to collect. Never the
 * customer's name, phone, address, delivery coordinates or notes (those
 * are returned by GET /driver/orders/{id} only once the driver has
 * accepted and the order is theirs). Times are server time; clients count
 * down with `expires_at` against `server_now`.
 *
 * @mixin DeliveryOffer
 */
class DriverOfferResource extends JsonResource
{
    /** Relations the resource reads (eager-load them). */
    public const WITH = ['driver', 'order.branch.storeOfRecord', 'order.city', 'order.deliveryArea', 'order.currency', 'order.items', 'order.payments.method', 'order.fulfilment'];

    public function toArray(Request $request): array
    {
        /** @var DeliveryOffer $offer */
        $offer = $this->resource;
        $order = $offer->order;
        $currency = $order->currency;
        // Stored units (old SYP) → displayed denomination (new SYP), once.
        $format = fn ($amount) => Denomination::presentString(Money::roundTo((string) $amount, $currency->decimals), $currency);
        $now = now();
        $open = $offer->status === DeliveryOfferStatus::Pending && $now->lessThan($offer->expires_at);

        return [
            'id' => $offer->id,
            'status' => $offer->status->value,
            'status_label' => $offer->status->publicLabel(),
            'order' => [
                'id' => $order->id,
                'order_number' => $order->order_number,
                'type' => $order->type,
                'type_label' => Label::of('order_type', $order->type),
                'scheduled_for' => $order->scheduled_for?->toIso8601String(),
                'items_count' => (int) $order->items->sum('quantity'),
                'lines_count' => $order->items->count(),
            ],
            'store' => [
                'id' => $order->branch?->storeOfRecord?->id,
                'name' => $order->branch?->storeOfRecord?->name,
                // 2026-12-31: as in the Customer API; null without a picture.
                'logo_url' => PublicFile::url($order->branch?->storeOfRecord?->logo),
                'logo_thumb_url' => PublicFile::url($order->branch?->storeOfRecord?->logo_thumb),
            ],
            'pickup' => [
                'branch_id' => $order->branch?->id,
                'name' => $order->branch?->name,
                'address' => $order->branch?->address,
                'lat' => $order->branch ? (float) $order->branch->lat : null,
                'lng' => $order->branch ? (float) $order->branch->lng : null,
                // 2026-12-17: driver's last position → branch, straight line (null when not recent).
                'driver_distance' => DistanceInfo::driverTo($offer->driver, $order->branch?->lat, $order->branch?->lng),
            ],
            'delivery' => [
                'city' => $order->city?->name,
                'area' => $order->deliveryArea?->name,
                'distance_km' => (float) $order->delivery_distance_km,
                // 2026-12-17: what distance_km measures (unchanged meaning).
                'distance_kind' => 'store_to_customer',
                'distance_basis' => DistanceInfo::basis($order->distance_method),
            ],
            'payment' => [
                'currency' => Denomination::currencyPayload($currency),
                'order_total' => $format($order->total),
                // 2026-12-31: the customer's delivery charge (part of order_total), not the driver's earnings.
                'delivery_fee' => $format($order->delivery_fee),
                'prepaid_amount' => $format(DriverDeliveryService::prepaid($order)),
                'cash_to_collect' => $format(DriverDeliveryService::cashDue($order)),
                // 2026-12-23: what the driver will pay the restaurant at pickup (null for older orders).
                'restaurant_payable' => $order->restaurant_payable_amount !== null ? $format($order->restaurant_payable_amount) : null,
            ],
            // 2026-12-26 (phase 6, additive): when the order is expected to be ready (null when not tracked).
            'preparation' => FulfilmentPresenter::offerSummary($order),
            'offered_at' => $offer->offered_at->toIso8601String(),
            'expires_at' => $offer->expires_at->toIso8601String(),
            'server_now' => $now->toIso8601String(),
            'remaining_seconds' => $open ? (int) $now->diffInSeconds($offer->expires_at, true) : 0,
            'responded_at' => $offer->responded_at?->toIso8601String(),
            'reject_reason' => $offer->reject_reason,
            'allowed_actions' => $open ? ['accept', 'reject'] : [],
        ];
    }
}
