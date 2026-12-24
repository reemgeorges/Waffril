<?php

namespace App\Filament\Resources\Stores\Pages;

use App\Filament\Concerns\CombinesRelationTabs;
use App\Filament\Resources\Stores\StoreResource;
use App\Filament\Resources\Stores\Support\StoreAccountActions;
use App\Filament\Support\TranslatableRecord;
use Filament\Resources\Pages\EditRecord;

class EditStore extends EditRecord
{
    use CombinesRelationTabs;
    use TranslatableRecord;

    protected static string $contentTabLabelKey = 'admin.stores.section_info';

    protected static ?string $contentTabIcon = 'heroicon-o-building-storefront';

    protected static string $resource = StoreResource::class;

    /** 2026-12-26 (phase 6): also opened by ?action=provisionStoreAccount after creating a store. */
    protected function getHeaderActions(): array
    {
        return [StoreAccountActions::provision(fn () => $this->getRecord())->color('gray')];
    }
}
