<?php

namespace App\Filament\Resources\CustomerOrderBlocks;

use App\Filament\Resources\CustomerOrderBlocks\Pages\ManageCustomerOrderBlocks;
use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Support\AdminResource;
use App\Filament\Support\BusinessAction;
use App\Filament\Support\Fields;
use App\Models\CustomerOrderBlock;
use App\Services\Customer\CustomerOrderBlockService;
use App\Support\Auth\AdminPermissions;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * WAFFRLI (2026-12-20) — phones blocked from placing orders (with or
 * without an account) and the full block/unblock history. Blocking a
 * phone and lifting a block are audited actions; rows are never edited or
 * deleted. Customers stay able to log in and follow their existing orders.
 */
class CustomerOrderBlockResource extends AdminResource
{
    protected static ?string $model = CustomerOrderBlock::class;

    protected static string $labelKey = 'customer_order_block';

    protected static string|\UnitEnum|null $navigationGroup = 'people';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-hand-raised';

    protected static ?int $navigationSort = 12;

    protected static ?string $navParent = CustomerResource::class;

    public static function canBlock(): bool
    {
        return AdminPermissions::currentAllows('customers.block_ordering');
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('phone')->label(__('admin.fields.phone'))->formatStateUsing(fn ($state) => Fields::ltr($state))->searchable(),
            TextColumn::make('user.first_name')->label(__('admin.resources.customer.singular'))->placeholder(__('admin.order_blocks.no_account'))
                ->formatStateUsing(fn ($state, CustomerOrderBlock $record) => $record->user?->fullName() ?? $state)
                ->url(fn (CustomerOrderBlock $record) => $record->user && CustomerResource::canViewAny() ? CustomerResource::getUrl('view', ['record' => $record->user]) : null),
            TextColumn::make('state')->label(__('admin.fields.status'))->badge()
                ->state(fn (CustomerOrderBlock $record) => $record->isActive() ? 'active' : 'lifted')
                ->formatStateUsing(fn ($state) => __('admin.order_blocks.state.'.$state))
                ->color(fn ($state) => $state === 'active' ? 'danger' : 'gray'),
            TextColumn::make('reason')->label(__('admin.order_blocks.reason'))->wrap()->limit(80),
            TextColumn::make('blockedBy.name')->label(__('admin.order_blocks.blocked_by'))->placeholder('—'),
            TextColumn::make('blocked_at')->label(__('admin.order_blocks.blocked_at'))->dateTime()->sortable(),
            TextColumn::make('unblockedBy.name')->label(__('admin.order_blocks.unblocked_by'))->placeholder('—')->toggleable(),
            TextColumn::make('unblocked_at')->label(__('admin.order_blocks.unblocked_at'))->dateTime()->placeholder('—')->sortable(),
            TextColumn::make('unblock_reason')->label(__('admin.order_blocks.unblock_note'))->placeholder('—')->wrap()->toggleable(isToggledHiddenByDefault: true),
        ])
            ->filters([
                SelectFilter::make('state')->label(__('admin.fields.status'))
                    ->options(['active' => __('admin.order_blocks.state.active'), 'lifted' => __('admin.order_blocks.state.lifted')])
                    ->default('active')
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        'active' => $query->whereNull('unblocked_at'),
                        'lifted' => $query->whereNotNull('unblocked_at'),
                        default => $query,
                    }),
                Filter::make('without_account')->label(__('admin.order_blocks.no_account'))->query(fn (Builder $query) => $query->whereNull('user_id')),
            ])
            ->recordActions([
                Action::make('unblock')->label(__('admin.order_blocks.unblock'))->icon('heroicon-o-lock-open')->color('success')
                    ->visible(fn (CustomerOrderBlock $record) => $record->isActive() && self::canBlock())
                    ->schema([Textarea::make('note')->label(__('admin.order_blocks.unblock_note'))->maxLength(500)->rows(2)])
                    ->requiresConfirmation()
                    ->action(fn (CustomerOrderBlock $record, array $data) => BusinessAction::run(
                        fn ($admin) => app(CustomerOrderBlockService::class)->unblock($record, $admin, $data['note'] ?? null),
                        __('admin.order_blocks.unblocked_done'))),
            ])
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['user', 'blockedBy', 'unblockedBy']))
            ->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => ManageCustomerOrderBlocks::route('/')];
    }
}
