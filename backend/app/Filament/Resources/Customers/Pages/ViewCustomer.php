<?php

namespace App\Filament\Resources\Customers\Pages;

use App\Filament\Concerns\CombinesRelationTabs;
use App\Filament\Concerns\RefreshesOnOperationalEvents;
use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Support\AssistedOtpActions;
use App\Filament\Support\BusinessAction;
use App\Models\User;
use App\Services\Customer\CustomerAccountService;
use App\Services\Customer\CustomerOrderBlockService;
use App\Support\Auth\AdminPermissions;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ViewRecord;

class ViewCustomer extends ViewRecord
{
    use CombinesRelationTabs;
    use RefreshesOnOperationalEvents;

    protected static string $resource = CustomerResource::class;

    protected static string $contentTabLabelKey = 'admin.customers.profile';

    protected static ?string $contentTabIcon = 'heroicon-o-user-circle';

    protected function getHeaderActions(): array
    {
        $service = fn () => app(CustomerAccountService::class);

        return [
            AssistedOtpActions::issue(),
            Action::make('suspend')->label(__('admin.customers.suspend'))->icon('heroicon-o-no-symbol')->color('danger')
                ->visible(fn (User $record) => ! $record->isSuspended() && ! $record->anonymized_at && AdminPermissions::currentAllows('customers.suspend'))
                ->schema([TextInput::make('reason')->label(__('admin.fields.suspension_reason'))->required()->maxLength(255)])
                ->requiresConfirmation()
                ->action(fn (User $record, array $data) => BusinessAction::run(fn ($admin) => $service()->suspend($record, $admin, $data['reason']))),
            Action::make('reactivate')->label(__('admin.customers.reactivate'))->icon('heroicon-o-check-circle')->color('success')
                ->visible(fn (User $record) => $record->isSuspended() && ! $record->anonymized_at && AdminPermissions::currentAllows('customers.suspend'))
                ->requiresConfirmation()
                ->action(fn (User $record) => BusinessAction::run(fn ($admin) => $service()->reactivate($record, $admin))),
            // 2026-12-20: block / unblock new orders (existing orders and login are unaffected).
            Action::make('blockOrdering')->label(__('admin.order_blocks.block'))->icon('heroicon-o-hand-raised')->color('danger')
                ->visible(fn (User $record) => ! $record->anonymized_at && AdminPermissions::currentAllows('customers.block_ordering')
                    && ! app(CustomerOrderBlockService::class)->isBlocked($record))
                ->schema([Textarea::make('reason')->label(__('admin.order_blocks.reason'))->required()->maxLength(500)->rows(3)])
                ->requiresConfirmation()->modalDescription(__('admin.order_blocks.block_help'))
                ->action(fn (User $record, array $data) => BusinessAction::run(fn ($admin) => app(CustomerOrderBlockService::class)->blockUser($record, $data['reason'], $admin), __('admin.order_blocks.blocked_done'))),
            Action::make('unblockOrdering')->label(__('admin.order_blocks.unblock'))->icon('heroicon-o-lock-open')->color('success')
                ->visible(fn (User $record) => AdminPermissions::currentAllows('customers.block_ordering')
                    && app(CustomerOrderBlockService::class)->isBlocked($record))
                ->schema([Textarea::make('note')->label(__('admin.order_blocks.unblock_note'))->maxLength(500)->rows(2)])
                ->requiresConfirmation()
                ->action(fn (User $record, array $data) => BusinessAction::run(fn ($admin) => app(CustomerOrderBlockService::class)->unblockUser($record, $admin, $data['note'] ?? null), __('admin.order_blocks.unblocked_done'))),
            Action::make('anonymize')->label(__('admin.customers.anonymize'))->icon('heroicon-o-user-minus')->color('danger')
                ->visible(fn (User $record) => $record->trashed() && ! $record->anonymized_at && AdminPermissions::currentAllows('customers.anonymize'))
                ->disabled(fn (User $record) => $service()->anonymizationBlockers($record) !== [])
                ->tooltip(fn (User $record) => implode(__('messages.sentence_separator'), $service()->anonymizationBlockers($record)) ?: null)
                ->requiresConfirmation()
                ->modalDescription(__('admin.customers.anonymize_warning'))
                ->action(fn (User $record) => BusinessAction::run(fn ($admin) => $service()->anonymize($record, $admin))),
        ];
    }

    /** The one-time display of a code issued by "Generate login code". */
    public function assistedOtpCodeAction(): Action
    {
        return AssistedOtpActions::show();
    }
}
