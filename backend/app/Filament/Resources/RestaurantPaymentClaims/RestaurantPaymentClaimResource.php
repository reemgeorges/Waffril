<?php

namespace App\Filament\Resources\RestaurantPaymentClaims;

use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\RestaurantPaymentClaims\Pages\ListRestaurantPaymentClaims;
use App\Filament\Support\AdminResource;
use App\Filament\Support\BusinessAction;
use App\Filament\Support\Fields;
use App\Filament\Support\RowActions;
use App\Filament\Support\TableDefaults;
use App\Models\RestaurantPaymentClaim;
use App\Services\Driver\RestaurantPaymentClaimService;
use App\Support\Auth\AdminPermissions;
use App\Support\Time\AdminTimezone;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Size;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

/**
 * WAFFRLI (driver phase 7) — restaurant payments a driver made while
 * offline, waiting for a decision. Approving records the payment for that
 * driver; nothing is approved automatically.
 */
class RestaurantPaymentClaimResource extends AdminResource
{
    protected static ?string $model = RestaurantPaymentClaim::class;

    protected static string $labelKey = 'restaurant_payment_claim';

    protected static string|\UnitEnum|null $navigationGroup = 'finance';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-receipt-percent';

    protected static ?int $navigationSort = 11;

    public static function getNavigationBadge(): ?string
    {
        $count = RestaurantPaymentClaim::query()->where('status', RestaurantPaymentClaim::STATUS_PENDING)->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function table(Table $table): Table
    {
        $can = fn () => AdminPermissions::currentAllows('settlements.manage');
        $time = fn ($at) => $at !== null ? AdminTimezone::format($at, TableDefaults::dateTimeFormat()) : null;

        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['order.branch.store', 'order.driver', 'order.restaurantPayment.driver', 'driver', 'currency', 'reviewedBy', 'submittedBy']))
            ->columns([
                TextColumn::make('order.order_number')->label(__('admin.fields.order_number'))->weight(FontWeight::SemiBold)
                    ->description(fn (RestaurantPaymentClaim $record) => $record->order?->branch?->store?->name)
                    ->searchable(query: fn ($query, string $search) => $query->whereHas('order', fn ($o) => $o->where('order_number', 'like', "%{$search}%"))
                        ->orWhereHas('driver', fn ($d) => $d->where('name', 'like', "%{$search}%")))
                    ->url(fn (RestaurantPaymentClaim $record) => AdminPermissions::currentAllows('orders.view') ? OrderResource::getUrl('view', ['record' => $record->order_id]) : null),
                TextColumn::make('driver.name')->label(__('admin.fields.driver'))
                    ->description(fn (RestaurantPaymentClaim $record) => match (true) {
                        $record->submitted_by_admin_id !== null => __('admin.restaurant_payment_checks.recorded_by', ['admin' => $record->submittedBy?->name ?? '—']),
                        $record->paid_at !== null => __('admin.restaurant_payment_claims.paid_at', ['time' => $time($record->paid_at)]),
                        default => __('admin.restaurant_payment_claims.paid_at_unknown'),
                    }),
                TextColumn::make('amount')->label(__('admin.restaurant_terms.payable'))->formatStateUsing(fn ($state, $record) => Fields::formatMoney($state, $record->currency)),
                TextColumn::make('order.status')->label(__('admin.fields.order_status'))->badge()
                    ->formatStateUsing(fn ($state) => $state?->label())->color(fn ($state) => $state?->color())
                    // What the reviewer must know first: the restaurant may already have been paid for this order.
                    ->description(function (RestaurantPaymentClaim $record) {
                        $payment = $record->order?->restaurantPayment;

                        return match (true) {
                            $payment !== null && $payment->id !== $record->order_restaurant_payment_id => __('admin.restaurant_payment_claims.recorded_by', ['driver' => $payment->driver?->name ?? '—']),
                            $record->order?->driver_id !== null && $record->order->driver_id !== $record->driver_id => __('admin.restaurant_payment_claims.now_with', ['driver' => $record->order->driver?->name ?? '—']),
                            default => null,
                        };
                    }),
                TextColumn::make('driver_note')->label(__('admin.fields.note'))->limit(80)->wrap()->placeholder('—')->visibleFrom('lg'),
                TextColumn::make('status')->label(__('admin.fields.status'))->badge()
                    ->formatStateUsing(fn ($state) => __("admin.requests.status_{$state}"))
                    ->color(fn ($state) => match ($state) {
                        'approved' => 'success', 'rejected' => 'danger', default => 'warning'
                    })
                    ->description(fn (RestaurantPaymentClaim $record) => collect([
                        $record->reviewedBy?->name, $record->review_note,
                        filled($record->earlier_statements) ? __('admin.restaurant_payment_claims.rejected_before', ['note' => last($record->earlier_statements)['review_note'] ?? '—']) : null,
                    ])->filter()->implode(' · ') ?: null),
                TextColumn::make('created_at')->label(__('admin.table.requested'))->since()->sortable()->tooltip(fn ($record) => $time($record->created_at)),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('admin.fields.status'))->options([
                    'pending' => __('admin.requests.status_pending'), 'approved' => __('admin.requests.status_approved'), 'rejected' => __('admin.requests.status_rejected'),
                ]),
                SelectFilter::make('driver_id')->label(__('admin.fields.driver'))->relationship('driver', 'name')->searchable()->preload(),
            ])
            ->recordActions([
                RowActions::primary(Action::make('approve')->label(__('admin.table.approve'))->icon('heroicon-m-check')->color('success')
                    ->visible(fn (RestaurantPaymentClaim $record) => $can() && $record->status !== RestaurantPaymentClaim::STATUS_APPROVED && $record->order?->restaurantPayment === null)
                    ->requiresConfirmation()
                    ->modalDescription(fn (RestaurantPaymentClaim $record) => __('admin.restaurant_payment_claims.approve_help', ['amount' => Fields::formatMoney($record->amount, $record->currency), 'driver' => $record->driver?->name]))
                    ->schema([Textarea::make('note')->label(__('admin.restaurant_payment_claims.note_to_driver'))->maxLength(500)])
                    ->action(fn (RestaurantPaymentClaim $record, array $data) => BusinessAction::run(fn ($admin) => app(RestaurantPaymentClaimService::class)->approve($record, $admin, $data['note'] ?? null)))),
                Action::make('reject')->label(__('admin.table.reject'))->icon('heroicon-m-x-mark')->color('danger')->button()->outlined()->size(Size::Small)
                    ->visible(fn (RestaurantPaymentClaim $record) => $can() && $record->status === RestaurantPaymentClaim::STATUS_PENDING)
                    ->modalDescription(__('admin.restaurant_payment_claims.reject_help'))
                    ->schema([Textarea::make('note')->label(__('admin.restaurant_payment_claims.note_to_driver'))->required()->maxLength(500)])
                    ->action(fn (RestaurantPaymentClaim $record, array $data) => BusinessAction::run(fn ($admin) => app(RestaurantPaymentClaimService::class)->reject($record, $admin, $data['note']))),
            ])
            ->defaultSort('created_at', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => ListRestaurantPaymentClaims::route('/')];
    }
}
