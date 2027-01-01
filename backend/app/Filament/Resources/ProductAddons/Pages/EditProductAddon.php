<?php

namespace App\Filament\Resources\ProductAddons\Pages;

use App\Filament\Resources\ProductAddons\ProductAddonResource;
use App\Filament\Support\BusinessAction;
use App\Filament\Support\TranslatableRecord;
use App\Services\Catalog\ProductAddonService;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditProductAddon extends EditRecord
{
    use TranslatableRecord;

    protected static string $resource = ProductAddonResource::class;

    protected function getHeaderActions(): array
    {
        return [ProductAddonResource::switchAction(false), ProductAddonResource::switchAction(true), ProductAddonResource::deleteAction()];
    }

    /** What saving does to the products that use the add-on. */
    public function getSubheading(): string
    {
        return __('admin.addons.edit_help');
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return app(ProductAddonService::class)->update($record, $data, BusinessAction::admin());
    }
}
