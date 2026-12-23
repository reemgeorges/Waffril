<?php

namespace App\Filament\Resources\StorePackages\Pages;

use App\Filament\Resources\StorePackages\StorePackageResource;
use App\Services\Audit\AdminAudit;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditStorePackage extends EditRecord
{
    use ValidatesPackage;

    protected static string $resource = StorePackageResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()];
    }

    protected function beforeSave(): void
    {
        $this->validatePackage();
    }

    protected function afterSave(): void
    {
        AdminAudit::log('catalog.package_updated', $this->record, ['price_currency' => $this->record->price_currency, 'price_amount' => (string) $this->record->price_amount]);
    }
}
