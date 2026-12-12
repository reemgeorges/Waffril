<?php

namespace App\Filament\Resources\Customers\Pages;

use App\Filament\Concerns\RefreshesOnOperationalEvents;
use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Support\AssistedOtpActions;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;

class ListCustomers extends ListRecords
{
    use RefreshesOnOperationalEvents;

    protected static string $resource = CustomerResource::class;

    /** The one-time display of a code issued from a row's "Generate login code". */
    public function assistedOtpCodeAction(): Action
    {
        return AssistedOtpActions::show();
    }
}
