<?php

namespace App\Filament\Resources\Customers;

use App\Filament\Resources\CustomerOrderBlocks\CustomerOrderBlockResource;
use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Resources\Customers\RelationManagers\AddressesRelationManager;
use App\Filament\Resources\Customers\RelationManagers\OrdersRelationManager;
use App\Filament\Resources\Customers\RelationManagers\WalletsRelationManager;
use App\Filament\Resources\PlusMemberships\PlusMembershipResource;
use App\Filament\Resources\PlusRequests\PlusRequestResource;
use App\Filament\Support\AdminResource;
use App\Filament\Support\AssistedOtpActions;
use App\Filament\Support\Columns;
use App\Filament\Support\Fields;
use App\Filament\Support\PlusStatus;
use App\Filament\Support\RowActions;
use App\Filament\Support\TableDefaults;
use App\Models\CustomerOrderBlock;
use App\Models\User;
use App\Services\Customer\CustomerOrderBlockService;
use App\Support\Time\AdminTimezone;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

/**
 * WAFFRLI (2026-10-31). Customers (users table). Admins can view
 * profiles, addresses, orders and wallet balances/history, and suspend,
 * reactivate or (when no obligation remains) finally anonymize an
 * account. Customers are never created or edited here; passwords, tokens
 * and OTP codes are never displayed; wallet balances cannot be edited.
 */
class CustomerResource extends AdminResource
{
    protected static ?string $model = User::class;

    protected static string $labelKey = 'customer';

    protected static string|\UnitEnum|null $navigationGroup = 'people';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-users';

    protected static ?int $navigationSort = 10;

    protected static ?string $slug = 'customers';

    public static function canCreate(): bool
    {
        return false;
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('admin.customers.profile'))->icon('heroicon-o-user-circle')->columns(3)->schema([
                TextEntry::make('id')->label('#'),
                TextEntry::make('full_name')->label(__('admin.fields.name'))->state(fn (User $record) => $record->fullName()),
                TextEntry::make('phone')->label(__('admin.fields.phone'))->placeholder('—'),
                TextEntry::make('email')->label(__('admin.fields.email'))->placeholder('—')->extraAttributes(['dir' => 'ltr', 'class' => 'wf-break']),
                TextEntry::make('email_verified_at')->label(__('admin.fields.email_verified_at'))->dateTime()->placeholder('—'),
                TextEntry::make('language')->label(__('admin.fields.language'))
                    ->formatStateUsing(fn ($state) => in_array($state, ['ar', 'en'], true) ? __("admin.languages.{$state}") : $state),
                TextEntry::make('created_at')->label(__('admin.fields.created_at'))->dateTime(),
                TextEntry::make('profile_completed_at')->label(__('admin.fields.profile_completed_at'))->dateTime()->placeholder('—'),
            ]),
            Section::make(__('admin.customers.account_state'))->icon('heroicon-o-shield-check')->columns(3)->schema([
                TextEntry::make('account_status')->label(__('admin.fields.account_status'))->badge()
                    ->color(fn ($state) => $state === User::ACCOUNT_SUSPENDED ? 'danger' : 'success')
                    ->formatStateUsing(fn ($state) => __("admin.customers.status_{$state}")),
                TextEntry::make('suspended_at')->label(__('admin.fields.suspended_at'))->dateTime()->placeholder('—'),
                TextEntry::make('suspension_reason')->label(__('admin.fields.suspension_reason'))->placeholder('—'),
                TextEntry::make('deleted_at')->label(__('admin.fields.deletion_requested_at'))->dateTime()->placeholder('—'),
                TextEntry::make('recovery_until')->label(__('admin.fields.recovery_until'))->dateTime()->placeholder('—'),
                TextEntry::make('anonymized_at')->label(__('admin.fields.anonymized_at'))->dateTime()->placeholder('—'),
            ]),
            // 2026-12-20: ordering block (by account or phone) and its history.
            Section::make(__('admin.order_blocks.section'))->icon('heroicon-o-hand-raised')->columnSpanFull()->columns(['default' => 1, 'sm' => 2, 'lg' => 4])->schema([
                TextEntry::make('ordering_block_state')->label(__('admin.fields.status'))->badge()
                    ->state(fn (User $record) => app(CustomerOrderBlockService::class)->isBlocked($record) ? __('admin.order_blocks.blocked') : __('admin.order_blocks.allowed'))
                    ->color(fn (User $record) => app(CustomerOrderBlockService::class)->isBlocked($record) ? 'danger' : 'success'),
                TextEntry::make('ordering_block_reason')->label(__('admin.order_blocks.reason'))->placeholder('—')
                    ->state(fn (User $record) => app(CustomerOrderBlockService::class)->activeFor($record)?->reason),
                TextEntry::make('ordering_block_by')->label(__('admin.order_blocks.blocked_by'))->placeholder('—')
                    ->state(fn (User $record) => ($b = app(CustomerOrderBlockService::class)->activeFor($record)) ? trim(($b->blockedBy?->name ?? '—').' · '.AdminTimezone::format($b->blocked_at, TableDefaults::dateFormat().' H:i')) : null),
                TextEntry::make('ordering_block_history')->label(__('admin.order_blocks.history'))
                    ->state(fn (User $record) => CustomerOrderBlock::query()->where(fn ($q) => $q->where('user_id', $record->id)->orWhere('phone', $record->phone))->count())
                    ->url(fn () => CustomerOrderBlockResource::canViewAny() ? CustomerOrderBlockResource::getUrl('index') : null),
            ]),
            // UX overhaul (2026-11-12): the customer's real PLUS situation.
            Section::make(__('admin.nav.plus'))->icon('heroicon-o-star')->columnSpanFull()->columns(['default' => 1, 'sm' => 2, 'lg' => 4])->schema([
                TextEntry::make('plus_state')->label(__('admin.fields.status'))->badge()
                    ->state(fn (User $record) => PlusStatus::for($record)['label'])
                    ->color(fn (User $record) => PlusStatus::for($record)['color'])
                    ->icon(fn (User $record) => PlusStatus::for($record)['icon']),
                TextEntry::make('plus_plan')->label(__('admin.fields.plan'))->placeholder('—')
                    ->state(fn (User $record) => PlusStatus::for($record)['plan']),
                TextEntry::make('plus_cycle')->label(__('admin.plus.current_cycle'))->placeholder('—')
                    ->state(fn (User $record) => ($c = PlusStatus::for($record)['cycle'])
                        ? AdminTimezone::format($c->starts_at, TableDefaults::dateFormat()).' – '.AdminTimezone::format($c->ends_at, TableDefaults::dateFormat()) : null),
                TextEntry::make('plus_free')->label(__('admin.plus.free_deliveries_remaining'))->placeholder('—')
                    ->state(fn (User $record) => ($c = PlusStatus::for($record)['cycle'])
                        ? max(0, (int) $c->free_deliveries_total - (int) $c->free_deliveries_used).' / '.(int) $c->free_deliveries_total : null),
                TextEntry::make('plus_pending')->label(__('admin.plus.pending_requests'))
                    ->state(fn (User $record) => PlusStatus::for($record)['pending'])
                    ->badge()->color(fn ($state) => $state > 0 ? 'warning' : 'gray')
                    ->url(fn (User $record) => PlusRequestResource::canViewAny() ? PlusRequestResource::getUrl('index') : null),
                TextEntry::make('plus_membership_link')->label(__('admin.plus.membership_page'))->placeholder('—')
                    ->state(fn (User $record) => $record->plusMembership ? __('admin.actions.open') : null)
                    ->url(fn (User $record) => $record->plusMembership && PlusMembershipResource::canViewAny()
                        ? PlusMembershipResource::getUrl('view', ['record' => $record->plusMembership]) : null)
                    ->color('primary')->icon('heroicon-m-arrow-top-right-on-square'),
            ]),
        ]);
    }

    /**
     * Customers (table UX overhaul 2026-11-12): who (name, phone, e-mail),
     * account state (active, suspended or deletion requested — one badge),
     * PLUS membership, orders (a link to them) and when they joined. One
     * search box covers name, phone and e-mail. "View customer" is the
     * primary action.
     */
    public static function table(Table $table): Table
    {
        $view = fn (User $record, ?string $tab = null) => static::getUrl('view', ['record' => $record]).($tab ? '?relation='.$tab : '');

        return $table
            ->columns([
                TextColumn::make('first_name')->label(__('admin.fields.name'))->weight(FontWeight::SemiBold)
                    ->formatStateUsing(fn ($state, User $record) => $record->fullName())
                    ->description(fn (User $record) => Fields::ltr($record->phone))
                    ->searchable(query: fn (Builder $query, string $search) => $query->where(fn ($q) => $q
                        ->where('first_name', 'like', "%{$search}%")->orWhere('last_name', 'like', "%{$search}%")
                        ->orWhere('name', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")))
                    ->sortable(['first_name', 'last_name']),
                TextColumn::make('email')->label(__('admin.fields.email'))->color('gray')->placeholder('—')->visibleFrom('lg'),
                TextColumn::make('account_status')->label(__('admin.fields.account_status'))->badge()
                    ->state(fn (User $record) => $record->trashed() ? 'deletion' : $record->account_status)
                    ->formatStateUsing(fn ($state) => $state === 'deletion' ? __('admin.table.deletion_requested') : __("admin.customers.status_{$state}"))
                    ->icon(fn ($state) => match ($state) {
                        User::ACCOUNT_SUSPENDED => 'heroicon-m-no-symbol',
                        'deletion' => 'heroicon-m-trash',
                        default => 'heroicon-m-check-circle',
                    })
                    ->color(fn ($state) => match ($state) {
                        User::ACCOUNT_SUSPENDED, 'deletion' => 'danger',
                        default => 'success',
                    }),
                // 2026-12-20: shown only while the customer is blocked from ordering.
                TextColumn::make('ordering_blocked')->label(__('admin.order_blocks.column'))->badge()
                    ->state(fn (User $record) => $record->ordering_blocked ? __('admin.order_blocks.blocked') : null)
                    ->color('danger')->icon('heroicon-m-hand-raised')->placeholder('—'),
                TextColumn::make('plus')->label(__('admin.nav.plus'))->badge()
                    ->state(fn (User $record) => PlusStatus::for($record)['label'])
                    ->color(fn (User $record) => PlusStatus::for($record)['color'])
                    ->icon(fn (User $record) => PlusStatus::for($record)['icon'])
                    ->description(fn (User $record) => ($p = PlusStatus::for($record))['state'] === PlusStatus::NONE ? null
                        : collect([$p['plan'], $p['cycle']?->ends_at ? __('admin.plus.until', ['date' => AdminTimezone::format($p['cycle']->ends_at, TableDefaults::dateFormat())]) : null])->filter()->implode(' · ')),
                Columns::countLink('orders_count', __('admin.resources.order.plural'), 'admin.table.orders_count', 'heroicon-m-shopping-bag',
                    fn (User $record) => $view($record, 'orders'), __('admin.table.open_customer_orders'))
                    ->counts('orders')->sortable()->visibleFrom('md'),
                TextColumn::make('created_at')->label(__('admin.table.joined'))->date()->sortable()->color('gray')->visibleFrom('lg'),
            ])
            ->searchPlaceholder(__('admin.table.search_customers'))
            ->filters([
                SelectFilter::make('account_status')->label(__('admin.fields.account_status'))->options([
                    User::ACCOUNT_ACTIVE => __('admin.customers.status_active'),
                    User::ACCOUNT_SUSPENDED => __('admin.customers.status_suspended'),
                ]),
                SelectFilter::make('plus')->label(__('admin.nav.plus'))
                    ->options([
                        PlusStatus::ACTIVE => __('admin.plus_status.active'),
                        PlusStatus::EXPIRED => __('admin.plus_status.expired'),
                        PlusStatus::PENDING => __('admin.plus_status.pending'),
                        PlusStatus::NONE => __('admin.plus_status.none'),
                    ])
                    ->query(fn (Builder $query, array $data) => PlusStatus::scope($query, $data['value'] ?? null)),
                TernaryFilter::make('has_orders')->label(__('admin.table.has_orders'))
                    ->trueLabel(__('admin.table.with_orders'))->falseLabel(__('admin.table.without_orders'))
                    ->queries(true: fn (Builder $query) => $query->has('orders'), false: fn (Builder $query) => $query->doesntHave('orders')),
                TernaryFilter::make('ordering_blocked')->label(__('admin.order_blocks.column'))
                    ->trueLabel(__('admin.order_blocks.blocked'))->falseLabel(__('admin.order_blocks.allowed'))
                    ->queries(true: fn (Builder $query) => $query->whereExists(CustomerOrderBlockService::blockedSubquery()->toBase()),
                        false: fn (Builder $query) => $query->whereNotExists(CustomerOrderBlockService::blockedSubquery()->toBase())),
                TrashedFilter::make()->label(__('admin.customers.deletion_requested')),
            ])
            ->modifyQueryUsing(fn (Builder $query) => PlusStatus::eagerLoad($query)->addSelect(['ordering_blocked' => CustomerOrderBlockService::blockedSubquery()]))
            ->recordActions([
                RowActions::primary(ViewAction::make()->label(__('admin.table.view_customer'))),
                // Beside "View": a real single-use login code for a verified customer (2026-12-12).
                AssistedOtpActions::issue()->button()->size('sm')->outlined(),
            ])
            ->defaultSort('id', 'desc');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withoutGlobalScopes([SoftDeletingScope::class]);
    }

    public static function getRelations(): array
    {
        // Everything about one customer in one place (UX overhaul 2026-11-12).
        return [
            'orders' => OrdersRelationManager::class,
            'wallets' => WalletsRelationManager::class,
            'addresses' => AddressesRelationManager::class,
            'plus' => RelationManagers\PlusRequestsRelationManager::class,
            'order-ratings' => RelationManagers\OrderRatingsRelationManager::class,
            'driver-ratings' => RelationManagers\DriverRatingsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCustomers::route('/'),
            'view' => ViewCustomer::route('/{record}'),
        ];
    }
}
