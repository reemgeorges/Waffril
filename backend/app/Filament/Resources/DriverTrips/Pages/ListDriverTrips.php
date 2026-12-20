<?php

namespace App\Filament\Resources\DriverTrips\Pages;

use App\Filament\Resources\DriverTrips\DriverTripResource;
use App\Models\DriverTrip;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListDriverTrips extends ListRecords
{
    protected static string $resource = DriverTripResource::class;

    public function getTabs(): array
    {
        return [
            'open' => Tab::make(__('admin.trips.open_trips'))->modifyQueryUsing(fn (Builder $query) => $query->whereIn('status', DriverTrip::OPEN_STATUSES))
                ->badge(fn () => DriverTrip::query()->open()->count()),
            'completed' => Tab::make(__('admin.trips.status.completed'))->modifyQueryUsing(fn (Builder $query) => $query->where('status', DriverTrip::STATUS_COMPLETED)),
            'review' => Tab::make(__('admin.trips.settlement.pending_review'))->modifyQueryUsing(fn (Builder $query) => $query->where('settlement_status', DriverTrip::SETTLEMENT_PENDING))
                ->badge(fn () => DriverTrip::query()->where('settlement_status', DriverTrip::SETTLEMENT_PENDING)->count() ?: null)->badgeColor('warning'),
            'all' => Tab::make(__('admin.table.all')),
        ];
    }
}
