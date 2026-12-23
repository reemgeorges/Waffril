<?php

namespace App\Filament\Resources\StorePackages\Pages;

use App\Filament\Resources\StorePackages\StorePackageResource;
use App\Services\Audit\AdminAudit;
use Filament\Resources\Pages\CreateRecord;

class CreateStorePackage extends CreateRecord
{
    use ValidatesPackage;

    protected static string $resource = StorePackageResource::class;

    protected function beforeCreate(): void
    {
        $this->validatePackage();
    }

    protected function afterCreate(): void
    {
        AdminAudit::log('catalog.package_created', $this->record, ['price_currency' => $this->record->price_currency, 'price_amount' => (string) $this->record->price_amount]);
    }
}
