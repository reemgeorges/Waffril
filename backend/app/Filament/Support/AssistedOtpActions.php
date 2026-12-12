<?php

namespace App\Filament\Support;

use App\Models\User;
use App\Services\Customer\Auth\AssistedOtpReauth;
use App\Services\Customer\Auth\AssistedOtpService;
use App\Support\Auth\AdminPermissions;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Text;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Enums\TextSize;
use Filament\Support\Enums\Width;
use Illuminate\Support\HtmlString;
use Livewire\Component;

/**
 * WAFFRLI (2026-12-12) — "Generate login code" for one customer, shared by the
 * Customers table and the customer page. It only drives the existing
 * AssistedOtpReauth (recent password re-confirmation) and
 * AssistedOtpService::issue (permission, switch, verification method, case,
 * reason, attestation, account state, rate limits, secure random code, 5-minute
 * expiry, hashed single-use storage, previous codes invalidated, audit without
 * the code). No authentication logic lives here.
 *
 * The code is then shown once in a second modal (code, copy button, expiry);
 * it exists only in that open modal and nowhere else.
 */
final class AssistedOtpActions
{
    public const ISSUE = 'generateLoginCode';

    public const SHOW = 'assistedOtpCode';

    /** Whether the current admin may use the feature at all (switch on + permission). */
    public static function available(): bool
    {
        return AssistedOtpService::enabled() && AdminPermissions::currentAllows('customers.assist_otp');
    }

    /** Accounts that may receive a code (suspended, deleted, anonymized or inactive accounts may not). */
    public static function eligible(User $record): bool
    {
        return ! $record->trashed() && ! $record->anonymized_at && $record->is_active && ! $record->isSuspended();
    }

    public static function issue(): Action
    {
        $methods = fn () => collect(AssistedOtpService::methods())->mapWithKeys(fn ($m) => [$m => __("admin.assisted_otp.methods.{$m}")])->all();

        return Action::make(self::ISSUE)
            ->label(__('admin.assisted_otp.generate_login_code'))
            ->icon('heroicon-o-key')
            ->color('primary')
            ->visible(fn (User $record) => self::available() && self::eligible($record))
            ->authorize(fn () => self::available())
            ->modalHeading(__('admin.assisted_otp.generate_login_code'))
            ->modalDescription(__('admin.assisted_otp.rules'))
            ->modalIcon('heroicon-o-key')
            ->modalWidth(Width::TwoExtraLarge)
            ->modalSubmitActionLabel(__('admin.assisted_otp.issue'))
            ->fillForm(fn (User $record) => ['phone' => $record->phone])
            ->schema([
                TextInput::make('phone')->label(__('admin.assisted_otp.phone'))->disabled()->dehydrated(false)->extraInputAttributes(['dir' => 'ltr']),
                TextInput::make('password')->label(__('admin.assisted_otp.password'))->password()->revealable(false)->autocomplete('current-password')
                    ->helperText(__('admin.assisted_otp.reauth_help'))
                    ->required(fn () => ! AssistedOtpReauth::fresh())
                    ->visible(fn () => ! AssistedOtpReauth::fresh()),
                Select::make('method')->label(__('admin.assisted_otp.method'))->options($methods)->required()->helperText(__('admin.assisted_otp.method_help')),
                TextInput::make('case_reference')->label(__('admin.assisted_otp.case'))->maxLength(64)->required(),
                Textarea::make('reason')->label(__('admin.assisted_otp.reason'))->rows(2)->minLength(10)->maxLength(500)->required(),
                Checkbox::make('attested')->label(__('admin.assisted_otp.attest'))->accepted(),
            ])
            ->action(function (User $record, array $data, Action $action, Component $livewire) {
                if (! AssistedOtpReauth::fresh()) {
                    $confirmed = BusinessAction::run(fn ($admin) => AssistedOtpReauth::confirm($admin, (string) ($data['password'] ?? '')) ?? true, __('admin.assisted_otp.reauth_ok'));
                    if ($confirmed === null) {
                        $action->halt();
                    }
                }
                $result = BusinessAction::run(fn ($admin) => app(AssistedOtpService::class)->issue($admin, [
                    'phone' => (string) $record->phone,
                    'method' => (string) ($data['method'] ?? ''),
                    'case_reference' => (string) ($data['case_reference'] ?? ''),
                    'reason' => (string) ($data['reason'] ?? ''),
                    'attested' => (bool) ($data['attested'] ?? false),
                ], request()->ip()), __('admin.assisted_otp.issued'));
                if (! is_array($result)) {
                    $action->halt();
                }
                $livewire->replaceMountedAction(self::SHOW, [
                    'code' => $result['code'], 'phone' => $result['phone_masked'], 'ttl' => $result['expires_in'],
                ]);
            });
    }

    /** Shows the code once: copy button, expiry; closing forgets the code and the re-confirmation. */
    public static function show(): Action
    {
        return Action::make(self::SHOW)
            ->modalHeading(__('admin.assisted_otp.code_title'))
            ->modalIcon('heroicon-o-shield-check')
            ->modalWidth(Width::Large)
            ->authorize(fn () => self::available())
            ->closeModalByClickingAway(false)
            ->schema(fn (array $arguments) => [
                Text::make((string) ($arguments['code'] ?? ''))->size(TextSize::Large)->fontFamily(FontFamily::Mono)->weight('bold')
                    ->extraAttributes(['dir' => 'ltr', 'data-testid' => 'assisted-otp-code', 'class' => 'tracking-[0.3em] text-3xl']),
                Text::make(__('admin.assisted_otp.code_help', ['phone' => (string) ($arguments['phone'] ?? ''), 'minutes' => intdiv((int) ($arguments['ttl'] ?? 0), 60)])),
                Text::make(new HtmlString('<span>'.e(__('admin.assisted_otp.expires_in', ['minutes' => intdiv((int) ($arguments['ttl'] ?? 0), 60)])).'</span>'))->color('warning'),
            ])
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('admin.assisted_otp.done'))
            ->extraModalFooterActions(fn (array $arguments) => [
                Action::make('copyCode')->label(__('admin.assisted_otp.copy'))->icon('heroicon-o-clipboard-document')->color('gray')
                    ->alpineClickHandler('window.navigator.clipboard.writeText('.json_encode((string) ($arguments['code'] ?? '')).')'),
            ]);
    }
}
