<?php

namespace App\Filament\Pages;

use App\Filament\Support\BusinessAction;
use App\Filament\Support\MapPicker;
use App\Models\Category;
use App\Models\StoreCategory;
use App\Services\Delivery\DeliveryOfferService;
use App\Services\Platform\PlatformSettingsService;
use App\Support\Auth\AdminPermissions;
use App\Support\Money\Denomination;
use App\Support\Phone\PhoneNumber;
use App\Support\Settings\PlatformSettings;
use App\Support\Trips\DriverPayPolicy;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;

/**
 * WAFFRLI (2026-10-31) — typed platform settings: general, support
 * contacts, operations, scheduled orders, delivery, catalog placeholder
 * rating, PLUS and maintenance (blocking NEW customer orders only).
 */
class PlatformSettingsPage extends Page
{
    protected static string|\UnitEnum|null $navigationGroup = 'platform';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected static ?int $navigationSort = 10;

    protected static ?string $slug = 'platform-settings';

    public ?array $data = [];

    public static function canAccess(): bool
    {
        return AdminPermissions::currentAllows('settings.manage');
    }

    public static function getNavigationLabel(): string
    {
        return __('admin.settings.title');
    }

    public function getTitle(): string
    {
        return __('admin.settings.title');
    }

    protected static function field(string $key): string
    {
        return str_replace('.', '__', $key);
    }

    public function mount(): void
    {
        $values = [];
        foreach (PlatformSettings::definitions() as $key => $definition) {
            $value = PlatformSettings::get($key);
            // 2026-12-20: pay amounts are shown in the displayed denomination of the pay currency.
            if ($definition['type'] === 'money' && $value !== null) {
                $value = Denomination::presentString((string) $value, DriverPayPolicy::currency());
            }
            $values[self::field($key)] = $value;
        }

        $this->form->fill($values);
    }

    /**
     * UX redesign round 2 (2026-11-11): the settings are grouped into tabs by
     * topic, with the sections of a tab side by side on wide screens, instead
     * of one long column. Fields, validation and saving are unchanged.
     */
    public const TABS = [
        'general' => ['icon' => 'heroicon-o-cog-6-tooth', 'groups' => ['general', 'support', 'operations', 'maintenance']],
        'orders' => ['icon' => 'heroicon-o-truck', 'groups' => ['scheduled_orders', 'orders', 'delivery', 'dispatch']],
        'catalog_plus' => ['icon' => 'heroicon-o-star', 'groups' => ['catalog', 'plus']],
        // 2026-12-20: office location (map picker) and driver pay.
        'trips' => ['icon' => 'heroicon-o-building-office-2', 'groups' => ['office', 'driver_pay']],
        // 2026-12-26 (phase 6): store confirmation, preparation times and operational alerts.
        'store_app' => ['icon' => 'heroicon-o-building-storefront', 'groups' => ['fulfilment', 'fulfilment_alerts']],
    ];

    private const GROUP_ICONS = [
        'general' => 'heroicon-o-building-office', 'support' => 'heroicon-o-lifebuoy', 'operations' => 'heroicon-o-clock',
        'maintenance' => 'heroicon-o-wrench-screwdriver', 'scheduled_orders' => 'heroicon-o-calendar-days', 'orders' => 'heroicon-o-calendar-days',
        'delivery' => 'heroicon-o-map', 'dispatch' => 'heroicon-o-paper-airplane', 'catalog' => 'heroicon-o-cube', 'plus' => 'heroicon-o-star',
        'office' => 'heroicon-o-building-office-2', 'driver_pay' => 'heroicon-o-banknotes',
        'fulfilment' => 'heroicon-o-building-storefront', 'fulfilment_alerts' => 'heroicon-o-bell-alert',
    ];

    public function form(Schema $schema): Schema
    {
        $sections = [];
        foreach (collect(PlatformSettings::definitions())->groupBy('group', true) as $group => $definitions) {
            $sections[$group] = Section::make(__("admin.settings.groups.{$group}"))->columns(2)
                ->icon(self::GROUP_ICONS[$group] ?? 'heroicon-o-adjustments-horizontal')
                // Dispatch B4: say whether delivery offers are live (env flag, not editable here).
                ->description($group === 'dispatch' ? (DeliveryOfferService::enabled() ? __('admin.settings.dispatch_enabled') : __('admin.settings.dispatch_disabled')) : null)
                ->columnSpan(in_array($group, ['dispatch', 'plus', 'maintenance', 'office', 'driver_pay'], true) ? 'full' : 1)
                ->schema(array_merge(
                    $definitions->map(fn ($definition, $key) => $this->input($key, $definition))->values()->all(),
                    // The office is picked on a map (click or drag); the fields stay editable.
                    $group === 'office' ? [MapPicker::point('office__lat', 'office__lng')] : [],
                ));
        }

        $tabs = [];
        $placed = [];
        foreach (self::TABS as $tab => $config) {
            $members = array_values(array_intersect_key($sections, array_flip($config['groups'])));
            $placed = array_merge($placed, $config['groups']);
            if ($members !== []) {
                $tabs[] = Tab::make(__("admin.settings.tabs.{$tab}"))->icon($config['icon'])
                    ->schema([Grid::make(['default' => 1, 'xl' => 2])->schema($members)]);
            }
        }
        // Any group not listed above still appears (in its own tab).
        foreach (array_diff_key($sections, array_flip($placed)) as $group => $section) {
            $tabs[] = Tab::make(__("admin.settings.groups.{$group}"))->schema([$section->columnSpanFull()]);
        }

        return $schema->components([
            Tabs::make('settings')->tabs($tabs)->persistTabInQueryString()->columnSpanFull()->contained(false),
        ])->statePath('data');
    }

    protected function input(string $key, array $definition)
    {
        $label = __("admin.settings.keys.{$key}");
        $name = self::field($key);

        return match ($definition['type']) {
            'bool' => Toggle::make($name)->label($label),
            'int' => TextInput::make($name)->label($label)->integer()->minValue($definition['min'] ?? 0)->maxValue($definition['max'] ?? null)->required(),
            'select' => Select::make($name)->label($label)->required()
                ->options(collect($definition['options'] ?? [])->mapWithKeys(fn ($option) => [$option => __("admin.settings.options.{$option}")])),
            'phone' => TextInput::make($name)->label($label)->tel()->regex('/^\+[1-9]\d{6,14}$/')->helperText(__('admin.help.e164')),
            'email' => TextInput::make($name)->label($label)->email()->maxLength(254)->nullable(),
            'text' => Textarea::make($name)->label($label)->rows(4)->maxLength(2000)->nullable()->columnSpanFull()
                ->extraInputAttributes(['dir' => 'auto']),
            'store_category' => Select::make($name)->label($label)->searchable()->placeholder(__('admin.settings.no_fallback'))
                ->options(fn () => StoreCategory::query()->orderBy('sort_order')->get()->mapWithKeys(fn ($c) => [$c->id => $c->name]))
                ->helperText(__('admin.help.fallback_category')),
            'product_category' => Select::make($name)->label($label)->searchable()->placeholder(__('admin.settings.no_fallback'))
                ->options(fn () => Category::query()->orderBy('sort_order')->get()->mapWithKeys(fn ($c) => [$c->id => $c->name]))
                ->helperText(__('admin.help.fallback_category')),
            'latitude' => TextInput::make($name)->label($label)->numeric()->minValue(-90)->maxValue(90)->extraInputAttributes(['dir' => 'ltr'])->live(onBlur: true),
            'longitude' => TextInput::make($name)->label($label)->numeric()->minValue(-180)->maxValue(180)->extraInputAttributes(['dir' => 'ltr'])->live(onBlur: true),
            'money' => TextInput::make($name)->label($label)->numeric()->minValue(0)
                ->rule('decimal:0,'.(int) Denomination::decimals(DriverPayPolicy::currency()))
                ->suffix(DriverPayPolicy::currency() ? (Denomination::displayName(DriverPayPolicy::currency()) ?? DriverPayPolicy::currency()->code) : null)
                ->extraInputAttributes(['dir' => 'ltr']),
            'timezone' => Select::make($name)->label($label)->options(array_combine(timezone_identifiers_list(), timezone_identifiers_list()))->searchable()->required(),
            // 2026-12-20: several support numbers (drag to reorder = display order).
            'phone_list' => Repeater::make($name)->label($label)->columnSpanFull()->defaultItems(0)
                ->maxItems($definition['max_items'] ?? 20)->reorderable()->collapsible()
                ->addActionLabel(__('admin.settings.support_phones.add'))
                ->itemLabel(fn (array $state) => trim(($state['phone'] ?? '').' '.($state['label']['ar'] ?? $state['label']['en'] ?? '')) ?: null)
                ->columns(['default' => 1, 'md' => 2])
                ->schema([
                    TextInput::make('phone')->label(__('admin.fields.phone'))->tel()->required()->maxLength(20)
                        ->helperText(__('admin.settings.support_phones.phone_help'))
                        ->rule(fn () => function (string $attribute, $value, \Closure $fail) {
                            if (PhoneNumber::contact((string) $value) === null) {
                                $fail(__('admin.settings.support_phones.invalid'));
                            }
                        })
                        ->dehydrateStateUsing(fn ($state) => PhoneNumber::contact((string) $state) ?? $state),
                    Grid::make(2)->schema([
                        Toggle::make('whatsapp')->label(__('admin.settings.support_phones.whatsapp'))->default(false)->inline(false),
                        Toggle::make('active')->label(__('admin.fields.is_active'))->default(true)->inline(false),
                    ]),
                    TextInput::make('label.ar')->label(__('admin.settings.support_phones.label').' (AR)')->maxLength(60)->extraInputAttributes(['dir' => 'rtl']),
                    TextInput::make('label.en')->label(__('admin.settings.support_phones.label').' (EN)')->maxLength(60)->extraInputAttributes(['dir' => 'ltr']),
                ]),
            'translated' => Grid::make(2)->columnSpanFull()->schema([
                TextInput::make("{$name}.ar")->label($label.' (AR)')->maxLength(500)->extraInputAttributes(['dir' => 'rtl']),
                TextInput::make("{$name}.en")->label($label.' (EN)')->maxLength(500)->extraInputAttributes(['dir' => 'ltr']),
            ]),
            default => TextInput::make($name)->label($label)->maxLength(500)->extraInputAttributes(['dir' => 'auto']),
        };
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make([Action::make('save')->label(__('admin.actions.save'))->submit('save')]),
                ]),
        ]);
    }

    public function save(): void
    {
        $state = $this->form->getState();
        $values = [];
        foreach (PlatformSettings::definitions() as $key => $definition) {
            $value = $state[self::field($key)] ?? null;
            if ($definition['type'] === 'money' && $value !== null && $value !== '' && is_numeric($value)) {
                // Typed in the displayed denomination → stored units (null = too many decimals → refused).
                $value = ($stored = Denomination::toStored((string) $value, DriverPayPolicy::currency())) !== null ? (string) $stored : 'invalid';
            }
            $values[$key] = $value;
        }

        BusinessAction::run(fn ($admin) => app(PlatformSettingsService::class)->save($values, $admin), __('admin.notifications.saved'));
    }
}
