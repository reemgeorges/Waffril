<?php

namespace App\Filament\Pages;

use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Support\BusinessAction;
use App\Models\User;
use App\Services\Testing\TestingModeService;
use App\Services\Testing\TestingReadiness;
use App\Support\Auth\AdminPermissions;
use App\Support\Testing\TestingMode;
use Filament\Actions\Action;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;

/**
 * WAFFRLI (2026-12-07) — "Testing mode": the platform switch, the branch
 * availability bypass, a read-only readiness audit and the list of
 * authorised test customers (authorised from Customers → "Authorize for
 * testing"). Requires `testing.manage`; every change is audited.
 */
class TestingModePage extends Page
{
    protected static bool $shouldRegisterNavigation = false;

    protected static string|\UnitEnum|null $navigationGroup = 'platform';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-beaker';

    protected static ?int $navigationSort = 90;

    protected static ?string $slug = 'testing-mode';

    public ?array $data = [];

    public static function canAccess(): bool
    {
        return AdminPermissions::currentAllows('testing.manage');
    }

    public static function getNavigationLabel(): string
    {
        return __('admin.testing.title');
    }

    public function getTitle(): string
    {
        return __('admin.testing.title');
    }

    public function mount(): void
    {
        $this->form->fill(['mode' => TestingMode::enabled(), 'bypass' => TestingMode::branchBypassConfigured()]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('admin.testing.switch_title'))->icon('heroicon-o-beaker')->description(__('admin.testing.switch_help'))->schema([
                Toggle::make('mode')->label(__('admin.testing.mode')),
                Toggle::make('bypass')->label(__('admin.testing.bypass'))->helperText(__('admin.testing.bypass_help')),
            ]),
        ])->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        $readiness = collect(TestingReadiness::checks())->map(fn ($c) => ($c['ok'] ? '✔ ' : '✖ ').__('admin.testing.checks.'.explode(':', $c['key'])[0]).' — '.$c['detail'])->all();
        $accounts = User::query()->where('is_test_account', true)->orderBy('id')->limit(50)->get()
            ->map(fn (User $u) => '#'.$u->id.' '.$u->fullName())->all();

        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])->id('form')->livewireSubmitHandler('save')
                ->footer([Actions::make([Action::make('save')->label(__('admin.actions.save'))->submit('save')])]),
            Section::make(__('admin.testing.readiness'))->icon('heroicon-o-clipboard-document-check')->description(__('admin.testing.readiness_help'))
                ->schema(array_map(fn ($line) => Text::make($line), $readiness)),
            Section::make(__('admin.testing.accounts'))->icon('heroicon-o-user-group')
                ->description(__('admin.testing.accounts_help', ['url' => CustomerResource::canViewAny() ? CustomerResource::getUrl('index') : '']))
                ->schema($accounts === [] ? [Text::make(__('admin.testing.no_accounts'))] : array_map(fn ($line) => Text::make($line), $accounts)),
        ]);
    }

    public function save(): void
    {
        $state = $this->form->getState();
        BusinessAction::run(function ($admin) use ($state) {
            $service = app(TestingModeService::class);
            $service->setMode($admin, (bool) ($state['mode'] ?? false));
            $service->setBranchBypass($admin, (bool) ($state['bypass'] ?? false));
        }, __('admin.notifications.saved'));
    }
}
