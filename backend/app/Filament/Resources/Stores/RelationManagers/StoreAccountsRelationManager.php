<?php

namespace App\Filament\Resources\Stores\RelationManagers;

use App\Filament\Concerns\RefreshesOnOperationalEvents;
use App\Filament\Resources\Stores\Support\StoreAccountActions;
use App\Filament\Support\BusinessAction;
use App\Filament\Support\RowActions;
use App\Models\DeviceToken;
use App\Models\OrderFulfilment;
use App\Models\StoreAccount;
use App\Services\StoreApp\StoreAccountService;
use App\Support\Auth\AdminPermissions;
use App\Support\Time\AdminTimezone;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Textarea;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * WAFFRLI (2026-12-26, phase 6) — Store → Store app accounts: who may use
 * the Store Application for this store, their scope, status, sessions and
 * activity. Requires `store_app.manage`. Every change goes through
 * StoreAccountService (permission, audit, session revocation).
 */
class StoreAccountsRelationManager extends RelationManager
{
    use RefreshesOnOperationalEvents;

    protected static string $relationship = 'accounts';

    protected static string|\BackedEnum|null $icon = 'heroicon-o-device-phone-mobile';

    public static function canViewForRecord($ownerRecord, string $pageClass): bool
    {
        return AdminPermissions::currentAllows('store_app.manage');
    }

    public static function getTitle($ownerRecord, string $pageClass): string
    {
        return __('fulfilment.store_app.accounts');
    }

    public static function getBadge($ownerRecord, string $pageClass): ?string
    {
        return (string) $ownerRecord->accounts()->usable()->count();
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    /** What the store did in its application in the last 30 days. */
    protected function usage(): string
    {
        $store = $this->getOwnerRecord();
        if (! $store->store_app_enabled) {
            return __('fulfilment.store_app.usage_off');
        }
        $row = OrderFulfilment::query()->where('store_id', $store->id)->where('processing_mode', OrderFulfilment::MODE_APP)->where('approved_at', '>=', now()->subDays(30))
            ->toBase()->selectRaw('COUNT(*) AS orders, SUM(CASE WHEN confirmation_method = ? THEN 1 ELSE 0 END) AS confirmed, SUM(CASE WHEN timeout_count > 0 THEN 1 ELSE 0 END) AS missed', [OrderFulfilment::METHOD_STORE])->first();

        return __('fulfilment.store_app.usage', ['orders' => (int) $row->orders, 'confirmed' => (int) $row->confirmed, 'missed' => (int) $row->missed]);
    }

    public function table(Table $table): Table
    {
        $status = fn (StoreAccount $record) => match (true) {
            ! $record->is_active => 'inactive',
            $record->suspended_at !== null => 'suspended',
            $record->must_change_password => 'waiting_first_login',
            default => 'active',
        };
        $service = fn (): StoreAccountService => app(StoreAccountService::class);

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['branches', 'store'])->withCount('tokens')
                ->addSelect(['push_devices' => DeviceToken::query()->selectRaw('COUNT(*)')->whereColumn('tokenable_id', 'store_accounts.id')
                    ->where('tokenable_type', (new StoreAccount)->getMorphClass())->where('is_active', true)]))
            ->heading(__('fulfilment.store_app.accounts'))
            ->description(fn () => $this->usage())
            ->columns([
                TextColumn::make('name')->label(__('fulfilment.store_app.employee_name'))->searchable()->weight(FontWeight::SemiBold)
                    ->description(fn (StoreAccount $record) => $record->username),
                TextColumn::make('role')->label(__('fulfilment.store_app.role'))->formatStateUsing(fn (string $state) => __('fulfilment.roles.'.$state))
                    ->description(fn (StoreAccount $record) => $record->all_branches ? __('fulfilment.pdf.all_branches') : $record->branches->map->name->implode('، ')),
                TextColumn::make('account_status')->label(__('admin.fields.status'))->badge()->state($status)
                    ->formatStateUsing(fn (string $state) => __('fulfilment.store_app.status.'.$state))
                    ->color(fn (string $state) => ['active' => 'success', 'suspended' => 'danger', 'waiting_first_login' => 'warning'][$state] ?? 'gray')
                    ->tooltip(fn (StoreAccount $record) => $record->suspended_reason),
                TextColumn::make('last_activity_at')->label(__('fulfilment.store_app.last_activity'))->since()->placeholder(__('fulfilment.store_app.never'))
                    ->description(fn (StoreAccount $record) => __('fulfilment.store_app.devices', ['sessions' => (int) $record->tokens_count, 'push' => (int) $record->push_devices])),
            ])
            ->headerActions([StoreAccountActions::provision(fn () => $this->getOwnerRecord())])
            ->recordActions([
                RowActions::primary(StoreAccountActions::edit())->visible(fn (StoreAccount $record) => $record->is_active),
                RowActions::more([
                    StoreAccountActions::resetPassword()->visible(fn (StoreAccount $record) => $record->isUsable()),
                    Action::make('sessions')->label(__('fulfilment.store_app.sessions'))->icon('heroicon-m-computer-desktop')
                        ->visible(fn (StoreAccount $record) => (int) $record->tokens_count > 0)
                        ->modalSubmitActionLabel(__('fulfilment.store_app.sign_out'))
                        ->schema(fn (StoreAccount $record) => [
                            CheckboxList::make('sessions')->label(__('fulfilment.store_app.sessions_choose'))->required()->bulkToggleable()
                                ->options($record->tokens()->latest('last_used_at')->limit(50)->get()->mapWithKeys(fn ($token) => [$token->id => $token->name.' — '
                                    .__('fulfilment.store_app.last_used', ['at' => $token->last_used_at ? AdminTimezone::format($token->last_used_at, 'Y-m-d H:i') : __('fulfilment.store_app.never')])])->all()),
                        ])
                        ->action(fn (StoreAccount $record, array $data) => BusinessAction::run(function ($admin) use ($record, $data, $service) {
                            foreach ($data['sessions'] as $id) {
                                $service()->revokeSessions($record, $admin, (int) $id);
                            }
                        })),
                    Action::make('signOutAll')->label(__('fulfilment.store_app.sign_out_all'))->icon('heroicon-m-arrow-right-start-on-rectangle')->requiresConfirmation()
                        ->visible(fn (StoreAccount $record) => (int) $record->tokens_count > 0)
                        ->action(fn (StoreAccount $record) => BusinessAction::run(fn ($admin) => $service()->revokeSessions($record, $admin))),
                    Action::make('suspend')->label(__('fulfilment.store_app.suspend'))->icon('heroicon-m-no-symbol')->color('danger')
                        ->visible(fn (StoreAccount $record) => $record->isUsable())->modalDescription(__('fulfilment.store_app.suspend_help'))->modalSubmitActionLabel(__('fulfilment.store_app.suspend'))
                        ->schema([Textarea::make('reason')->label(__('fulfilment.admin.reason'))->required()->minLength(3)->maxLength(500)])
                        ->action(fn (StoreAccount $record, array $data) => BusinessAction::run(fn ($admin) => $service()->suspend($record, (string) $data['reason'], $admin))),
                    Action::make('reactivate')->label(__('fulfilment.store_app.reactivate'))->icon('heroicon-m-check-circle')->color('success')->requiresConfirmation()
                        ->visible(fn (StoreAccount $record) => ! $record->isUsable())->modalDescription(__('fulfilment.store_app.reactivate_help'))
                        ->action(fn (StoreAccount $record) => BusinessAction::run(fn ($admin) => $service()->reactivate($record, $admin))),
                    Action::make('deactivate')->label(__('fulfilment.store_app.deactivate'))->icon('heroicon-m-archive-box')->color('danger')->requiresConfirmation()
                        ->visible(fn (StoreAccount $record) => $record->is_active)->modalDescription(__('fulfilment.store_app.deactivate_help'))
                        ->action(fn (StoreAccount $record) => BusinessAction::run(fn ($admin) => $service()->deactivate($record, $admin))),
                ]),
            ])
            ->defaultSort('id')
            ->emptyStateHeading(__('fulfilment.store_app.no_accounts'))
            ->emptyStateDescription(__('fulfilment.store_app.no_accounts_help'))
            ->emptyStateIcon('heroicon-o-device-phone-mobile');
    }
}
