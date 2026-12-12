<?php

namespace App\Filament\Pages;

use App\Filament\Support\BusinessAction;
use App\Services\Customer\Auth\AssistedOtpReauth;
use App\Services\Customer\Auth\AssistedOtpService;
use App\Support\Auth\AdminPermissions;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Enums\TextSize;
use Livewire\Attributes\Locked;

/**
 * WAFFRLI (2026-12-07) — "OTP assistance": issue one single-use login code
 * for a customer whose WhatsApp/SMS delivery fails, AFTER independently
 * verifying them. Hidden and refused unless waffrli.assisted_otp.enabled and
 * the admin holds `customers.assist_otp`; the password must be re-confirmed
 * recently. The code is shown once and is not kept anywhere (see
 * App\Services\Customer\Auth\AssistedOtpService and docs/security/assisted-otp.md).
 */
class AssistedOtpPage extends Page
{
    protected static string|\UnitEnum|null $navigationGroup = 'people';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-lifebuoy';

    protected static ?int $navigationSort = 90;

    protected static ?string $slug = 'otp-assistance';

    public ?array $data = [];

    #[Locked]
    public ?string $issuedCode = null;

    #[Locked]
    public ?string $issuedFor = null;

    #[Locked]
    public int $issuedTtl = 0;

    public static function canAccess(): bool
    {
        return AssistedOtpService::enabled() && AdminPermissions::currentAllows('customers.assist_otp');
    }

    public static function getNavigationLabel(): string
    {
        return __('admin.assisted_otp.nav_label');
    }

    public function getTitle(): string
    {
        return __('admin.assisted_otp.title');
    }

    public function mount(): void
    {
        $this->form->fill([]);
    }

    public function form(Schema $schema): Schema
    {
        $methods = collect(AssistedOtpService::methods())->mapWithKeys(fn ($m) => [$m => __("admin.assisted_otp.methods.{$m}")])->all();

        return $schema->components([
            Section::make(__('admin.assisted_otp.step_reauth'))->icon('heroicon-o-lock-closed')
                ->description(__('admin.assisted_otp.reauth_help'))
                ->visible(fn () => ! AssistedOtpReauth::fresh() && $this->issuedCode === null)
                ->schema([TextInput::make('password')->label(__('admin.assisted_otp.password'))->password()->revealable(false)->autocomplete('current-password')]),
            Section::make(__('admin.assisted_otp.step_issue'))->icon('heroicon-o-key')
                ->description(__('admin.assisted_otp.rules'))
                ->visible(fn () => AssistedOtpReauth::fresh() && $this->issuedCode === null)
                ->columns(2)->schema([
                    TextInput::make('phone')->label(__('admin.assisted_otp.phone'))->tel()->maxLength(24)->required()->helperText(__('admin.assisted_otp.phone_help')),
                    Select::make('method')->label(__('admin.assisted_otp.method'))->options($methods)->required()->helperText(__('admin.assisted_otp.method_help')),
                    TextInput::make('case_reference')->label(__('admin.assisted_otp.case'))->maxLength(64)->required(),
                    Textarea::make('reason')->label(__('admin.assisted_otp.reason'))->rows(2)->minLength(10)->maxLength(500)->required(),
                    Checkbox::make('attested')->label(__('admin.assisted_otp.attest'))->accepted()->columnSpanFull(),
                ]),
        ])->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])->id('form')->footer([
                Actions::make([
                    Action::make('reauth')->label(__('admin.assisted_otp.confirm_password'))->action('confirmPassword')
                        ->visible(fn () => ! AssistedOtpReauth::fresh() && $this->issuedCode === null),
                    Action::make('issue')->label(__('admin.assisted_otp.issue'))->action('issue')->requiresConfirmation()
                        ->modalDescription(__('admin.assisted_otp.issue_confirm'))
                        ->visible(fn () => AssistedOtpReauth::fresh() && $this->issuedCode === null),
                ]),
            ]),
            Section::make(__('admin.assisted_otp.code_title'))->icon('heroicon-o-shield-check')->visible(fn () => $this->issuedCode !== null)->schema([
                Text::make(fn () => $this->issuedCode)->size(TextSize::Large)->fontFamily(FontFamily::Mono)->weight('bold'),
                Text::make(fn () => __('admin.assisted_otp.code_help', ['phone' => $this->issuedFor, 'minutes' => intdiv($this->issuedTtl, 60)])),
                Actions::make([Action::make('done')->label(__('admin.assisted_otp.done'))->color('gray')->action('forgetCode')]),
            ]),
        ]);
    }

    public function confirmPassword(): void
    {
        $password = (string) ($this->form->getState()['password'] ?? '');
        BusinessAction::run(function ($admin) use ($password) {
            AssistedOtpReauth::confirm($admin, $password);
            $this->data = [];
        }, __('admin.assisted_otp.reauth_ok'));
    }

    public function issue(): void
    {
        $state = $this->form->getState();
        $result = BusinessAction::run(fn ($admin) => app(AssistedOtpService::class)->issue($admin, [
            'phone' => (string) ($state['phone'] ?? ''), 'method' => (string) ($state['method'] ?? ''),
            'case_reference' => (string) ($state['case_reference'] ?? ''), 'reason' => (string) ($state['reason'] ?? ''),
            'attested' => (bool) ($state['attested'] ?? false),
        ], request()->ip()), __('admin.assisted_otp.issued'));

        if (is_array($result)) {
            [$this->issuedCode, $this->issuedFor, $this->issuedTtl] = [$result['code'], $result['phone_masked'], $result['expires_in']];
            $this->data = [];
        }
    }

    /** Hides the code for good: it exists nowhere else. */
    public function forgetCode(): void
    {
        [$this->issuedCode, $this->issuedFor, $this->issuedTtl] = [null, null, 0];
        AssistedOtpReauth::forget();
    }
}
