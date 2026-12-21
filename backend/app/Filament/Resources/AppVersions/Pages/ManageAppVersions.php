<?php

namespace App\Filament\Resources\AppVersions\Pages;

use App\Filament\Resources\AppVersions\AppVersionResource;
use Filament\Resources\Pages\ManageRecords;

class ManageAppVersions extends ManageRecords
{
    protected static string $resource = AppVersionResource::class;
}
