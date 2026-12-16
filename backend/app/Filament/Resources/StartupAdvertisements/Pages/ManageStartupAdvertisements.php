<?php

namespace App\Filament\Resources\StartupAdvertisements\Pages;

use App\Filament\Resources\StartupAdvertisements\StartupAdvertisementResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageStartupAdvertisements extends ManageRecords
{
    protected static string $resource = StartupAdvertisementResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
