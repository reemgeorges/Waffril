<?php

namespace App\Filament\Resources\RestaurantPaymentClaims\Pages;

use App\Filament\Concerns\RefreshesOnOperationalEvents;
use App\Filament\Resources\RestaurantPaymentClaims\RestaurantPaymentClaimResource;
use Filament\Resources\Pages\ListRecords;

class ListRestaurantPaymentClaims extends ListRecords
{
    use RefreshesOnOperationalEvents;

    protected static string $resource = RestaurantPaymentClaimResource::class;
}
