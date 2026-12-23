<?php

namespace App\Support\Orders;

use App\Models\Offer;
use App\Models\Store;
use App\Support\Money\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * WAFFRLI (2026-12-23) — THE restaurant discount split (one server-side
 * implementation; checkout snapshots its result on the order).
 *
 * The restaurant gives the platform `stores.restaurant_discount_percent` on
 * the merchandise it sells in EVERY order. Customers never see it and pay
 * exactly what they paid before (subtotal − offers − PLUS + delivery).
 *
 * Public offers carry their own funding (`offers.funded_by`, snapshotted per
 * order line as `order_items.offer_funded_by`):
 *  - restaurant: the restaurant sells at the offer price — the offer lowers
 *    the base the restaurant is paid on;
 *  - platform, or unspecified (offers created before funding was recorded —
 *    the legacy effect is kept: the restaurant is paid as if the offer did
 *    not exist): the platform absorbs the offer.
 *
 *   base                 = subtotal − restaurant-funded offers
 *   restaurant discount  = round(base × restaurant% / 100)               (D)
 *   restaurant payable   = base − D                       (never reduced by PLUS)
 *   net                  = D − PLUS merchandise discount − platform-funded offers
 *   platform retained    = max(0, net)
 *   platform subsidy     = max(0, −net)   explicit platform cost beyond the
 *                          restaurant's funding (reason recorded)
 *
 * Identity, always: (subtotal − offers − PLUS) − restaurant payable
 *                   = platform retained − platform subsidy.
 *
 * Example (no offers): subtotal 100,000, restaurant 20 %, PLUS 10 %:
 *   regular → pays 100,000 (+ delivery); payable 80,000; retained 20,000
 *   PLUS    → pays  90,000 (+ delivery); payable 80,000; retained 10,000
 *   PLUS override 30 % → payable 80,000; retained 0; subsidy 10,000
 *
 * Delivery fees are never part of it.
 */
final class RestaurantTerms
{
    public const BASIS_CONFIGURED = 'configured';

    public const BASIS_NOT_CONFIGURED = 'not_configured';

    public const FUNDED_RESTAURANT = 'restaurant';

    public const FUNDED_PLATFORM = 'platform';

    /** Offer created before funding was recorded: the platform absorbs it (legacy effect). */
    public const FUNDED_UNSPECIFIED = 'unspecified';

    public const SUBSIDY_PLUS = 'plus_exceeds_restaurant_discount';

    public const SUBSIDY_OFFER = 'platform_funded_offer_exceeds_restaurant_discount';

    /** The snapshot value for an order line's offer. */
    public static function offerFunding(?Offer $offer): ?string
    {
        if ($offer === null) {
            return null;
        }

        return in_array($offer->funded_by, [self::FUNDED_RESTAURANT, self::FUNDED_PLATFORM], true) ? $offer->funded_by : self::FUNDED_UNSPECIFIED;
    }

    /**
     * @return array{percent: string, base: BigDecimal, discount: BigDecimal, payable: BigDecimal, platform_retained: BigDecimal,
     *               platform_subsidy: BigDecimal, subsidy_reason: ?string, restaurant_funded_offers: BigDecimal,
     *               platform_funded_offers: BigDecimal, basis: string}
     */
    public static function compute(?Store $store, BigDecimal $subtotal, BigDecimal $restaurantFundedOffers, BigDecimal $platformFundedOffers, BigDecimal $plusDiscount, int $decimals): array
    {
        $configured = $store?->restaurant_discount_percent !== null;
        $percent = $configured ? BigDecimal::of((string) $store->restaurant_discount_percent) : BigDecimal::zero();
        $percent = $percent->isLessThan(0) ? BigDecimal::zero() : ($percent->isGreaterThan(100) ? BigDecimal::of(100) : $percent);

        $base = $subtotal->minus($restaurantFundedOffers);
        $base = $base->isLessThan(0) ? BigDecimal::zero() : $base;
        $discount = Money::roundTo($base->multipliedBy($percent)->dividedBy(100, 8, RoundingMode::HALF_UP), $decimals);
        $payable = $base->minus($discount);
        $net = $discount->minus($plusDiscount)->minus($platformFundedOffers);
        $subsidy = $net->isNegative() ? $net->negated() : BigDecimal::zero();

        return [
            'percent' => (string) $percent->toScale(4),
            'base' => $base,
            'discount' => $discount,
            'payable' => $payable,
            'platform_retained' => $net->isNegative() ? BigDecimal::zero() : $net,
            'platform_subsidy' => $subsidy,
            'subsidy_reason' => $subsidy->isZero() ? null : ($plusDiscount->isPositive() ? self::SUBSIDY_PLUS : self::SUBSIDY_OFFER),
            'restaurant_funded_offers' => $restaurantFundedOffers,
            'platform_funded_offers' => $platformFundedOffers,
            'basis' => $configured ? self::BASIS_CONFIGURED : self::BASIS_NOT_CONFIGURED,
        ];
    }
}
