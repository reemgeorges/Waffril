<?php

namespace App\Filament\Support;

use App\Models\BranchProduct;
use App\Models\BranchProductOption;
use App\Models\Currency;
use App\Models\ProductAddon;
use App\Models\Store;
use App\Services\Currency\OperationalMoney;
use App\Support\Catalog\CatalogPrice;
use App\Support\Money\Denomination;
use App\Support\Money\Money;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Tables\Columns\TextColumn;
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

    /** The unit staff type and read SYP in: "ل.س جديدة" / "new SYP" (never the internal key "new"). */
    public static function sypLabel(): string
    {
        $name = Denomination::displayName(self::syp());

        return $name === null ? 'SYP' : __('admin.pricing.syp_unit.'.$name);
    }

    /**
     * Changing the currency empties the amount: the same number in another
     * currency is another price (2.5 USD is not 2.5 SYP), so it is typed again.
     */
    public static function currency(string $name, string $amountField): Select
    {
        return Select::make($name)->label(__('admin.pricing.original_currency'))->live()
            ->placeholder(__('admin.pricing.legacy_base'))
            ->options([CatalogPrice::SYP => __('admin.pricing.currencies.SYP'), CatalogPrice::USD => __('admin.pricing.currencies.USD')])
            ->afterStateUpdated(function ($state, $old, Set $set) use ($amountField): void {
                if ($state !== $old) {
                    $set($amountField, null);
                }
            })
            ->helperText(__('admin.pricing.currency_help'));
    }

    public static function amount(string $name, string $currencyField): TextInput
    {
        return TextInput::make($name)->label(__('admin.pricing.original_amount'))->numeric()->minValue(0)
            ->visible(fn (Get $get) => filled($get($currencyField)))
            ->required(fn (Get $get) => filled($get($currencyField)))
            ->live(onBlur: true)
            ->suffix(fn (Get $get) => $get($currencyField) === CatalogPrice::SYP ? self::sypLabel() : $get($currencyField))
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
                $s = $store($get);
                $stored = CatalogPrice::sypStored($currency, $amount, $s);
                if ($stored === null) {
                    return __('admin.pricing.store_rate_required');
                }

                return $currency === CatalogPrice::USD
                    ? self::customerPrice($currency, $amount, $s)
                    : __('admin.pricing.preview_syp', ['price' => Denomination::presentString(Money::roundTo($stored, (int) ($syp?->decimals ?? 0)), $syp).' '.self::sypLabel()]);
            });
    }

    /**
     * A price exactly as it was entered: "USD 2.50" for a USD price, the SYP
     * price (displayed denomination) for a SYP one. No exchange rate is ever
     * applied; a missing price is a dash, never zero.
     */
    public static function original(?string $currency, mixed $amount): string
    {
        if ($currency === null || $amount === null || $amount === '') {
            return '—';
        }
        $code = strtoupper($currency);

        return Fields::formatMoney((string) $amount, once(fn () => Currency::query()->where('code', $code)->first()) ?? new Currency(['code' => $code, 'decimals' => 2]), exact: true);
    }

    /** What customers pay for a USD price: "= 240.00 ل.س جديدة للعملاء …" (null for SYP prices: the same number). */
    public static function customerPrice(?string $currency, mixed $amount, ?Store $store): ?string
    {
        if ($currency === null || strtoupper($currency) !== CatalogPrice::USD || $amount === null || $amount === '') {
            return null;
        }
        $syp = self::syp();
        $stored = CatalogPrice::sypStored($currency, $amount, $store);

        return $stored === null ? __('admin.pricing.store_rate_required') : __('admin.pricing.preview', [
            'price' => Denomination::presentString(Money::roundTo($stored, (int) ($syp?->decimals ?? 0)), $syp).' '.self::sypLabel(),
            'rate' => Denomination::presentRate((string) CatalogPrice::rate($store), $syp),
        ]);
    }

    /**
     * Price column of the branch tables: the price in the currency it was
     * entered in. A row without an original currency was entered through the
     * base price field, so it follows that field: the operational currency
     * when staff type in it, otherwise the base currency. Display only.
     */
    public static function column(TextColumn $column, string $currencyField, string $amountField, bool $signed = false): TextColumn
    {
        $name = $column->getName();
        $sign = fn (mixed $value) => $signed && is_numeric($value) && (float) $value > 0 ? '+' : '';

        return $column
            ->formatStateUsing(fn ($state, Model $record) => match (true) {
                $record->{$currencyField} !== null => $sign($record->{$amountField}).self::original($record->{$currencyField}, $record->{$amountField}),
                OperationalMoney::inputEnabled() => $sign($state).Fields::catalogMoney($state),
                default => $sign($state).Fields::formatMoney($state, OperationalMoney::base(), exact: true),
            })
            ->tooltip(fn (?Model $record, $livewire) => match (true) {
                $record === null => null,
                $record->{$currencyField} !== null => self::customerPrice($record->{$currencyField}, $record->{$amountField}, $record->store ?? $livewire->getOwnerRecord()->store),
                default => Fields::storedTooltip($record->getRawOriginal($name)),
            });
    }

    /** The store's USD→SYP rate, typed per 1 USD in the displayed denomination. */
    public static function storeRate(): TextInput
    {
        return TextInput::make('usd_to_syp_rate')->label(__('admin.pricing.store_rate'))->numeric()->minValue(0)
            ->suffix(fn () => self::sypLabel().' / 1 USD')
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
                ->whereIn('branch_product_id', BranchProduct::query()->where('store_id', $store->id)->select('id'))->exists()
            || ProductAddon::query()->where('store_id', $store->id)->where('price_currency', CatalogPrice::USD)->exists();
    }
}
