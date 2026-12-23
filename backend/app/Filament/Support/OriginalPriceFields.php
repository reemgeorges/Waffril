<?php

namespace App\Filament\Support;

use App\Models\BranchProduct;
use App\Models\BranchProductOption;
use App\Models\Currency;
use App\Models\Store;
use App\Support\Catalog\CatalogPrice;
use App\Support\Money\Denomination;
use App\Support\Money\Money;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Model;

/**
 * WAFFRLI (2026-12-23) — dashboard fields for prices with an original
 * currency (USD × the store's own rate, or SYP) and the store's
 * USD→SYP rate. Amounts are typed in the DISPLAYED denomination (new SYP,
 * like every other admin money field) and stored in stored units (old SYP);
 * USD amounts as typed. A preview shows the resulting customer SYP price.
 */
final class OriginalPriceFields
{
    public static function syp(): ?Currency
    {
        return Currency::query()->where('code', CatalogPrice::SYP)->first();
    }

    public static function currency(string $name): Select
    {
        return Select::make($name)->label(__('admin.pricing.original_currency'))->live()
            ->placeholder(__('admin.pricing.legacy_base'))
            ->options([CatalogPrice::SYP => __('admin.pricing.currencies.SYP'), CatalogPrice::USD => __('admin.pricing.currencies.USD')])
            ->helperText(__('admin.pricing.currency_help'));
    }

    public static function amount(string $name, string $currencyField): TextInput
    {
        return TextInput::make($name)->label(__('admin.pricing.original_amount'))->numeric()->minValue(0)
            ->visible(fn (Get $get) => filled($get($currencyField)))
            ->required(fn (Get $get) => filled($get($currencyField)))
            ->live(onBlur: true)
            ->suffix(fn (Get $get) => $get($currencyField) === CatalogPrice::SYP ? (Denomination::displayName(self::syp()) ?? 'SYP') : $get($currencyField))
            ->rule(fn (Get $get) => $get($currencyField) === CatalogPrice::SYP ? 'decimal:0,'.(int) Denomination::decimals(self::syp()) : 'decimal:0,4')
            ->afterStateHydrated(function (TextInput $component, $state, ?Model $record) use ($currencyField) {
                if ($state !== null && $state !== '' && $record?->{$currencyField} === CatalogPrice::SYP) {
                    $component->state(Denomination::presentString((string) $state, self::syp()));
                }
            })
            ->dehydrateStateUsing(function ($state, Get $get) use ($currencyField) {
                if ($state === null || $state === '' || $get($currencyField) !== CatalogPrice::SYP) {
                    return $state;
                }

                return (string) (Denomination::toStored((string) $state, self::syp()) ?? $state);
            });
    }

    /** "= 240.00 ل.س for customers (store rate: 1 USD = 120 ل.س)" */
    public static function preview(string $currencyField, string $amountField, \Closure $store): TextEntry
    {
        return TextEntry::make($amountField.'_preview')->label(__('admin.pricing.customer_price'))
            ->visible(fn (Get $get) => filled($get($currencyField)))
            ->state(function (Get $get) use ($currencyField, $amountField, $store) {
                $currency = $get($currencyField);
                $typed = $get($amountField);
                if (! filled($currency) || ! is_numeric($typed)) {
                    return '—';
                }
                $syp = self::syp();
                $amount = $currency === CatalogPrice::SYP ? (string) (Denomination::toStored((string) $typed, $syp) ?? $typed) : (string) $typed;
                $s = $store();
                $stored = CatalogPrice::sypStored($currency, $amount, $s);
                if ($stored === null) {
                    return __('admin.pricing.store_rate_required');
                }

                return __('admin.pricing.preview', [
                    'price' => Denomination::presentString(Money::roundTo($stored, (int) ($syp?->decimals ?? 0)), $syp).' '.(Denomination::displayName($syp) ?? 'SYP'),
                    'rate' => $currency === CatalogPrice::USD ? Denomination::presentRate((string) CatalogPrice::rate($s), $syp) : '—',
                ]);
            });
    }

    /** Table description: "2 USD × 120 = 240.00 ل.س" / "300.00 ل.س (SYP)" / null for base prices. */
    public static function describe(?string $currency, mixed $amount, ?Store $store): ?string
    {
        if ($currency === null) {
            return null;
        }
        $syp = self::syp();
        $stored = CatalogPrice::sypStored($currency, $amount, $store);
        $name = Denomination::displayName($syp) ?? 'SYP';
        if ($stored === null) {
            return $amount.' USD — '.__('admin.pricing.store_rate_required');
        }
        $price = Denomination::presentString(Money::roundTo($stored, (int) ($syp?->decimals ?? 0)), $syp).' '.$name;

        return $currency === CatalogPrice::USD
            ? Money::of((string) $amount)->stripTrailingZeros().' USD × '.Denomination::presentRate((string) CatalogPrice::rate($store), $syp).' = '.$price
            : $price.' (SYP)';
    }

    /** The store's USD→SYP rate, typed per 1 USD in the displayed denomination. */
    public static function storeRate(): TextInput
    {
        return TextInput::make('usd_to_syp_rate')->label(__('admin.pricing.store_rate'))->numeric()->minValue(0)
            ->suffix(fn () => (Denomination::displayName(self::syp()) ?? 'SYP').' / 1 USD')
            ->helperText(__('admin.pricing.store_rate_help'))
            ->rule('gt:0')
            ->afterStateHydrated(fn (TextInput $component, $state) => $component->state($state !== null && $state !== '' ? Denomination::presentRate((string) $state, self::syp()) : null))
            ->dehydrateStateUsing(fn ($state) => $state === null || $state === '' ? null : (string) Money::of((string) $state)->multipliedBy(Denomination::factor(self::syp())))
            // Required while the store still has USD prices (an empty value would leave them unpriceable).
            ->required(fn (?Store $record) => $record !== null && self::storeUsesUsd($record))
            ->validationMessages(['required' => __('admin.pricing.store_rate_in_use')]);
    }

    public static function storeUsesUsd(Store $store): bool
    {
        return BranchProduct::query()->where('store_id', $store->id)->where('price_currency', CatalogPrice::USD)->exists()
            || BranchProductOption::query()->where('price_delta_currency', CatalogPrice::USD)
                ->whereIn('branch_product_id', BranchProduct::query()->where('store_id', $store->id)->select('id'))->exists();
    }
}
