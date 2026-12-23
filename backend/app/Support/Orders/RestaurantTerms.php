<?php

namespace App\Support\Orders;

use App\Models\Store;
use App\Support\Money\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * WAFFRLI (2026-12-23) — THE restaurant discount split (one server-side
 * implementation; checkout snapshots its result on the order).
 *
 * The restaurant gives the platform `stores.restaurant_discount_percent` on
 * the merchandise of EVERY order. Customers never see it and pay exactly
 * what they paid before (subtotal − offers − PLUS + delivery).
 *
 *   base                = merchandise the restaurant sells
 *                         (subtotal − public offers when offers are
 *                         restaurant-funded [default]; the gross subtotal
 *                         when config says the platform funds offers)
 *   restaurant discount = round(base × restaurant% / 100)
 *   restaurant payable  = base − restaurant discount
 *   platform retained   = merchandise the customer pays − restaurant payable
 *                       = restaurant discount − customer PLUS merchandise
 *                         discount (no offers) — negative only when a PLUS
 *                         override exceeds the restaurant's discount.
 *
 * Example (no offers): subtotal 100,000, restaurant 20 %, PLUS 10 %:
 *   regular  → pays 100,000 (+ delivery); payable 80,000; retained 20,000
 *   PLUS     → pays  90,000 (+ delivery); payable 80,000; retained 10,000
 *
 * Delivery fees are never part of it.
 */
final class RestaurantTerms
{
    public const BASIS_CONFIGURED = 'configured';

    public const BASIS_NOT_CONFIGURED = 'not_configured';

    /**
     * @return array{percent: string, base: BigDecimal, discount: BigDecimal, payable: BigDecimal, platform_retained: BigDecimal, basis: string}
     */
    public static function compute(?Store $store, BigDecimal $subtotal, BigDecimal $offerDiscount, BigDecimal $plusDiscount, int $decimals): array
    {
        $configured = $store?->restaurant_discount_percent !== null;
        $percent = $configured ? BigDecimal::of((string) $store->restaurant_discount_percent) : BigDecimal::zero();
        $percent = $percent->isLessThan(0) ? BigDecimal::zero() : ($percent->isGreaterThan(100) ? BigDecimal::of(100) : $percent);

        $base = self::offersFundedByPlatform() ? $subtotal : $subtotal->minus($offerDiscount);
        $base = $base->isLessThan(0) ? BigDecimal::zero() : $base;
        $discount = Money::roundTo($base->multipliedBy($percent)->dividedBy(100, 8, RoundingMode::HALF_UP), $decimals);
        $payable = $base->minus($discount);
        $customerMerchandise = $subtotal->minus($offerDiscount)->minus($plusDiscount);

        return [
            'percent' => (string) $percent->toScale(4),
            'base' => $base,
            'discount' => $discount,
            'payable' => $payable,
            'platform_retained' => $customerMerchandise->minus($payable),
            'basis' => $configured ? self::BASIS_CONFIGURED : self::BASIS_NOT_CONFIGURED,
        ];
    }

    public static function offersFundedByPlatform(): bool
    {
        return config('waffrli.restaurant_terms.offers_funded_by', 'restaurant') === 'platform';
    }
}
