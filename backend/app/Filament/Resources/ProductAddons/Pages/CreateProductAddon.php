<?php

namespace App\Filament\Resources\ProductAddons\Pages;

use App\Filament\Resources\ProductAddons\ProductAddonResource;
use App\Filament\Support\BusinessAction;
use App\Services\Catalog\ProductAddonService;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateProductAddon extends CreateRecord
{
    protected static string $resource = ProductAddonResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        return app(ProductAddonService::class)->create((int) $data['store_id'], $data, BusinessAction::admin());
    }
}
