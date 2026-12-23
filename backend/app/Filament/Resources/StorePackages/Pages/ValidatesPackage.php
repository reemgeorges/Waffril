<?php

namespace App\Filament\Resources\StorePackages\Pages;

use App\Exceptions\BusinessRuleException;
use App\Filament\Support\OriginalPriceFields;
use App\Services\Catalog\StorePackageService;
use App\Support\Money\Denomination;
use Filament\Notifications\Notification;
use Illuminate\Validation\ValidationException;

/** Runs StorePackageService::validateDefinition on the submitted form before any write. */
trait ValidatesPackage
{
    protected function validatePackage(): void
    {
        $data = $this->form->getRawState();
        $currency = strtoupper((string) ($data['price_currency'] ?? ''));
        $amount = $data['price_amount'] ?? null;
        if ($currency === 'SYP' && is_numeric($amount)) {
            $amount = (string) (Denomination::toStored((string) $amount, OriginalPriceFields::syp()) ?? $amount);
        }
        $items = collect($data['items'] ?? [])->map(fn ($i) => [
            'product_id' => (int) ($i['product_id'] ?? 0), 'quantity' => (int) ($i['quantity'] ?? 0), 'options' => array_values($i['options'] ?? []),
        ])->values()->all();
        try {
            app(StorePackageService::class)->validateDefinition((int) ($data['store_id'] ?? $this->record?->store_id), $items, $currency, $amount);
        } catch (BusinessRuleException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();
            throw ValidationException::withMessages(['data.items' => $e->getMessage()]);
        }
    }
}
