<?php

namespace App\Filament\Resources\Stores\Support;

use App\Exceptions\BusinessRuleException;
use App\Filament\Support\BusinessAction;
use App\Models\Branch;
use App\Models\Store;
use App\Models\StoreAccount;
use App\Services\StoreApp\ProvisionedCredentials;
use App\Services\StoreApp\StoreAccountService;
use App\Support\Auth\AdminPermissions;
use App\Support\StoreApp\StorePermissions;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * WAFFRLI (2026-12-26, phase 6) — creating store accounts and issuing their
 * temporary credentials. The PDF is produced in memory and returned in the
 * same authenticated response: it has no URL, is never stored and cannot be
 * downloaded again (a lost sheet is replaced with a new password).
 */
final class StoreAccountActions
{
    public static function provision(Closure $store): Action
    {
        return Action::make('provisionStoreAccount')->label(__('fulfilment.store_app.new_account'))->icon('heroicon-m-user-plus')
            ->visible(fn () => AdminPermissions::currentAllows('store_app.manage'))
            ->modalWidth(Width::TwoExtraLarge)->modalDescription(__('fulfilment.store_app.new_account_help'))
            ->modalSubmitActionLabel(__('fulfilment.store_app.create_and_download'))
            ->schema(fn () => [
                // One key per opened form: pressing twice, or a retry, never makes a second account.
                Hidden::make('provision_key')->default(fn () => (string) Str::uuid()),
                ...self::accountFields($store()),
                Select::make('pdf_language')->label(__('fulfilment.store_app.sheet_language'))->options(self::languages())->default('ar')->required()->selectablePlaceholder(false),
            ])
            ->action(function (array $data) use ($store): ?StreamedResponse {
                $issued = self::quietly(fn ($admin) => app(StoreAccountService::class)->provision($store(), $data, $admin, (string) $data['provision_key']));

                return $issued !== null ? self::deliver($issued) : null;
            });
    }

    public static function edit(): Action
    {
        return Action::make('editAccount')->label(__('fulfilment.store_app.edit_account'))->icon('heroicon-m-pencil-square')->modalWidth(Width::TwoExtraLarge)
            ->fillForm(fn (StoreAccount $record) => [
                'name' => $record->name, 'role' => $record->role, 'language' => $record->language, 'all_branches' => $record->all_branches,
                'branch_ids' => $record->branches->pluck('id')->map(fn ($id) => (string) $id)->all(),
                'permissions' => $record->permissions ?? StorePermissions::all(),
            ])
            ->schema(fn (StoreAccount $record) => self::accountFields($record->store, creating: false))
            ->action(fn (StoreAccount $record, array $data) => BusinessAction::run(fn ($admin) => app(StoreAccountService::class)->update($record, $data, $admin)));
    }

    public static function resetPassword(): Action
    {
        return Action::make('resetStorePassword')->label(__('fulfilment.store_app.reset_password'))->icon('heroicon-m-key')->color('warning')
            ->requiresConfirmation()->modalDescription(__('fulfilment.store_app.reset_help'))->modalSubmitActionLabel(__('fulfilment.store_app.reset_and_download'))
            ->schema([Select::make('pdf_language')->label(__('fulfilment.store_app.sheet_language'))->options(self::languages())
                ->default(fn (StoreAccount $record) => $record->language)->required()->selectablePlaceholder(false)])
            ->action(function (StoreAccount $record, array $data): ?StreamedResponse {
                $issued = self::quietly(fn ($admin) => app(StoreAccountService::class)->resetPassword($record, $admin, $data['pdf_language']));

                return $issued !== null ? self::deliver($issued) : null;
            });
    }

    /** Refusals are shown; success is announced together with the download. */
    private static function quietly(Closure $callback): ?ProvisionedCredentials
    {
        try {
            return $callback(BusinessAction::admin());
        } catch (BusinessRuleException $e) {
            Notification::make()->title(__('admin.notifications.refused'))->body($e->getMessage())->danger()->send();

            return null;
        }
    }

    private static function deliver(ProvisionedCredentials $issued): ?StreamedResponse
    {
        if ($issued->pdf === null) {
            Notification::make()->title(__('fulfilment.store_app.already_created', ['username' => $issued->account->username]))
                ->body(__('fulfilment.store_app.already_created_help'))->warning()->persistent()->send();

            return null;
        }
        Notification::make()->title(__('fulfilment.store_app.issued', ['username' => $issued->account->username]))
            ->body(__('fulfilment.store_app.issued_help'))->success()->persistent()->send();
        BusinessAction::refreshPanel();
        $pdf = $issued->pdf;

        return response()->streamDownload(function () use ($pdf): void {
            echo $pdf;
        }, $issued->filename(), ['Content-Type' => 'application/pdf', 'Cache-Control' => 'no-store, private']);
    }

    /** @return array<mixed> */
    private static function accountFields(Store $store, bool $creating = true): array
    {
        return array_values(array_filter([
            TextInput::make('name')->label(__('fulfilment.store_app.employee_name'))->required()->minLength(2)->maxLength(120),
            $creating ? TextInput::make('username')->label(__('fulfilment.store_app.username'))->maxLength(40)->extraInputAttributes(['dir' => 'ltr', 'autocomplete' => 'off'])
                ->placeholder(__('fulfilment.store_app.username_auto'))->helperText(__('fulfilment.store_app.username_help')) : null,
            Radio::make('role')->label(__('fulfilment.store_app.role'))->required()->default(StoreAccount::ROLE_MANAGER)->live()
                ->options([StoreAccount::ROLE_MANAGER => __('fulfilment.roles.manager'), StoreAccount::ROLE_EMPLOYEE => __('fulfilment.roles.employee')])
                ->descriptions([StoreAccount::ROLE_MANAGER => __('fulfilment.store_app.manager_help'), StoreAccount::ROLE_EMPLOYEE => __('fulfilment.store_app.employee_help')]),
            Toggle::make('all_branches')->label(__('fulfilment.store_app.all_branches'))->default(true)->live()
                ->helperText(__('fulfilment.store_app.all_branches_help'))->visible(fn (Get $get) => $get('role') === StoreAccount::ROLE_MANAGER),
            CheckboxList::make('branch_ids')->label(__('admin.resources.branch.plural'))->bulkToggleable()
                ->options(fn () => $store->branches()->get()->mapWithKeys(fn (Branch $b) => [$b->id => $b->name])->all())
                ->required()->visible(fn (Get $get) => $get('role') !== StoreAccount::ROLE_MANAGER || ! $get('all_branches')),
            Select::make('language')->label(__('fulfilment.store_app.app_language'))->options(self::languages())->default('ar')->required()->selectablePlaceholder(false),
            Section::make(__('fulfilment.store_app.permissions'))->collapsed()->compact()->schema([
                CheckboxList::make('permissions')->hiddenLabel()->default(StorePermissions::all())
                    ->options(collect(StorePermissions::all())->mapWithKeys(fn (string $p) => [$p => __('fulfilment.permissions.'.$p)])->all())
                    ->helperText(__('fulfilment.store_app.permissions_help')),
            ]),
        ]));
    }

    /** @return array<string, string> */
    private static function languages(): array
    {
        return ['ar' => 'العربية', 'en' => 'English'];
    }
}
