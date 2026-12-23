<?php

namespace App\Filament\Resources\StorePackages\Pages;

use App\Filament\Resources\StorePackages\StorePackageResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListStorePackages extends ListRecords
{
    protected static string $resource = StorePackageResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
