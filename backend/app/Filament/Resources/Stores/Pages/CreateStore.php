<?php

namespace App\Filament\Resources\Stores\Pages;

use App\Filament\Resources\Stores\StoreResource;
use App\Support\Auth\AdminPermissions;
use Filament\Resources\Pages\CreateRecord;

class CreateStore extends CreateRecord
{
    protected static string $resource = StoreResource::class;

    /** 2026-12-26 (phase 6): a store created with the application goes straight to its first account. */
    protected function getRedirectUrl(): string
    {
        return $this->getRecord()->fresh()->store_app_enabled && AdminPermissions::currentAllows('store_app.manage')
            ? StoreResource::getUrl('edit', ['record' => $this->getRecord(), 'relation' => 'store_app', 'action' => 'provisionStoreAccount'])
            : parent::getRedirectUrl();
    }
}
