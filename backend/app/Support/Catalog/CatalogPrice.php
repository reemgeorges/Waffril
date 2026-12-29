<?php

namespace App\Support\Catalog;

use App\Exceptions\BusinessRuleException;
use App\Models\BranchProduct;
use App\Models\BranchProductOption;
use App\Models\Currency;
use App\Models\Store;
use App\Services\Functional\Currency\CurrencyConverter;
use App\Support\Money\Money;
use Brick\Math\BigDecimal;

/**
 * WAFFRLI (2026-12-23) — THE catalog price resolver (checkout, cart
 * previews, catalog listings and packages all use it).
 *
 * A branch price (and an option price delta) may carry an ORIGINAL
 * currency and amount (`price_currency` USD|SYP, `price_amount`):
 *  - SYP: the amount is the SYP price (stored units: old pounds).
 *  - USD: SYP price = USD amount × the STORE's own rate
 *    (stores.usd_to_syp_rate, stored units: old SYP per 1 USD). No rate →
 *    the item cannot be priced (never an invented or global rate).
 * The result is then expressed in the order / display currency: SYP
 * directly; USD for a USD-priced item in a USD order; otherwise converted
 * from SYP with the platform converter. Rounded to the target currency's
 * decimals with the Money conventions (BigDecimal, HALF_UP).
 *
 * Rows WITHOUT an original currency (everything created before
 * 2026-12-23) keep the existing path: the base-currency `price` converted
 * with the caller's converter — unchanged prices for existing products.
 */
final class CatalogPrice
{
    public const USD = 'USD';

    public const SYP = 'SYP';

    public const CURRENCIES = [self::SYP, self::USD];

    /** SYP (stored units) for an original price, or null when it cannot be priced (USD without a store rate). */
    public static function sypStored(?string $currency, mixed $amount, ?Store $store): ?BigDecimal
    {
        if ($currency === null || $amount === null || $amount === '') {
            return null;
        }
        $value = Money::of((string) $amount);

        return match (strtoupper($currency)) {
            self::SYP => $value,
            self::USD => self::rate($store) !== null ? $value->multipliedBy(self::rate($store)) : null,
            default => null,
        };
    }

    /** The store's positive USD→SYP rate (stored units), or null. */
    public static function rate(?Store $store): ?BigDecimal
    {
        $rate = $store?->usd_to_syp_rate;
        if ($rate === null || $rate === '' || ! is_numeric((string) $rate)) {
            return null;
        }
        $value = BigDecimal::of((string) $rate);

        return $value->isPositive() ? $value : null;
    }

    /**
     * An original price expressed in $target (stored units, rounded to its decimals).
     *
     * @param  callable(string): BigDecimal  $legacy  base-currency amount → target (used when no original currency)
     */
    public static function inTarget(?string $currency, mixed $amount, ?Store $store, Currency $target, mixed $legacyBase, callable $legacy): BigDecimal
    {
        if ($currency === null ? $legacyBase === null : ($amount === null || $amount === '')) {
            // No price is not a price of zero: the item cannot be ordered.
            throw new BusinessRuleException(__('messages.customer.item_unavailable'), 422, errorCode: 'item_unavailable');
        }
        if ($currency === null) {
            return $legacy((string) $legacyBase);
        }
        $currency = strtoupper($currency);
        $decimals = (int) $target->decimals;
        if (strtoupper((string) $target->code) === $currency) {
            return Money::roundTo(Money::of((string) $amount), $decimals);
        }
        $syp = self::sypStored($currency, $amount, $store);
        if ($syp === null) {
            throw new BusinessRuleException(__('messages.customer.item_unavailable'), 422, errorCode: 'item_unavailable');
        }
        if (strtoupper((string) $target->code) === self::SYP) {
            return Money::roundTo($syp, $decimals);
        }
        $sypCurrency = Currency::query()->where('code', self::SYP)->first();
        if ($sypCurrency === null) {
            throw new BusinessRuleException(__('messages.customer.currency_not_payable'), 422);
        }

        return Money::roundTo(app(CurrencyConverter::class)->convert((string) $syp, $sypCurrency, $target), $decimals);
    }

    /** @param  callable(string): BigDecimal  $legacy */
    public static function productUnit(BranchProduct $bp, Store $store, Currency $target, callable $legacy): BigDecimal
    {
        return self::inTarget($bp->price_currency, $bp->price_amount, $store, $target, $bp->price, $legacy);
    }

    /** @param  callable(string): BigDecimal  $legacy */
    public static function optionDelta(BranchProductOption $option, Store $store, Currency $target, callable $legacy): BigDecimal
    {
        return self::inTarget($option->price_delta_currency, $option->price_delta_amount, $store, $target, $option->price_delta, $legacy);
    }

    /** False when an original USD price exists but the store has no rate (the item cannot be ordered). */
    public static function priceable(?string $currency, ?Store $store): bool
    {
        return $currency === null || strtoupper($currency) !== self::USD || self::rate($store) !== null;
    }

    /**
     * What is stored on the order item (never recalculated later).
     *
     * @return array<string, mixed>|null
     */
    public static function snapshot(?string $currency, mixed $amount, ?Store $store, BigDecimal $final, Currency $target): ?array
    {
        if ($currency === null) {
            return null;
        }

        return [
            'original_currency' => strtoupper($currency),
            'original_amount' => Money::toStorage((string) $amount),
            'store_usd_to_syp_rate' => strtoupper($currency) === self::USD && self::rate($store) !== null ? (string) self::rate($store)->stripTrailingZeros() : null,
            'syp_amount' => ($syp = self::sypStored($currency, $amount, $store)) !== null ? Money::toStorage($syp) : null,
            'final_amount' => Money::toStorage($final),
            'final_currency' => $target->code,
        ];
    }

    /**
     * The base-currency equivalent kept in the legacy `price` / `price_delta`
     * columns (reports, min-order displays): USD as is when the base is USD,
     * otherwise converted with the platform converter. Informational only:
     * customer prices always come from the original currency.
     */
    public static function baseEquivalent(string $currency, mixed $amount, ?Store $store): string
    {
        $base = Currency::query()->default()->first();
        $source = Currency::query()->where('code', strtoupper($currency))->first();
        if ($base === null || $source === null) {
            return Money::toStorage('0');
        }
        if ($source->id === $base->id) {
            return Money::toStorage((string) $amount);
        }
        $syp = self::sypStored($currency, $amount, $store);
        $sypCurrency = Currency::query()->where('code', self::SYP)->first();
        if ($syp === null || $sypCurrency === null) {
            return Money::toStorage('0');
        }

        return Money::toStorage(app(CurrencyConverter::class)->convert((string) $syp, $sypCurrency, $base));
    }
}
