<?php

namespace App\Filament\Resources\StartupAdvertisements;

use App\Filament\Support\OptimizedImageUpload;
use App\Filament\Resources\StartupAdvertisements\Pages\ManageStartupAdvertisements;
use App\Filament\Support\AdminResource;
use App\Models\Product;
use App\Models\StartupAdvertisement;
use App\Models\Store;
use App\Support\Database\JsonSearch;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

/**
 * WAFFRLI (2026-12-16) — startup advertisements (one popup per app launch).
 * Same permission as the other app content (content.manage, via
 * StartupAdvertisementPolicy). The destination picker follows the type:
 * active stores, or active products (labelled with their store).
 */
class StartupAdvertisementResource extends AdminResource
{
    protected static ?string $model = StartupAdvertisement::class;

    protected static string $labelKey = 'startup_advertisement';

    protected static string|\UnitEnum|null $navigationGroup = 'content';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-megaphone';

    protected static ?int $navigationSort = 11;

    /** @return array<string, string> */
    public static function typeOptions(): array
    {
        return [
            StartupAdvertisement::TYPE_STORE => __('admin.startup_ads.type.store'),
            StartupAdvertisement::TYPE_PRODUCT => __('admin.startup_ads.type.product'),
        ];
    }

    /** @return array<int, string> search results for the destination picker */
    public static function searchDestinations(?string $type, string $search): array
    {
        $search = trim($search);

        return match ($type) {
            StartupAdvertisement::TYPE_STORE => Store::query()->where('is_active', true)
                ->when($search !== '', fn ($q) => $q->where(fn ($w) => JsonSearch::apply($w, 'name', $search)->orWhere('slug', 'like', '%'.$search.'%')))
                ->orderBy('id')->limit(50)->get()->mapWithKeys(fn (Store $s) => [$s->id => self::storeLabel($s)])->all(),
            StartupAdvertisement::TYPE_PRODUCT => Product::query()->where('is_active', true)->with('store')
                ->when($search !== '', fn ($q) => $q->where(fn ($w) => JsonSearch::apply($w, 'name', $search)
                    ->orWhereHas('store', fn ($s) => JsonSearch::apply($s, 'name', $search))))
                ->orderBy('id')->limit(50)->get()->mapWithKeys(fn (Product $p) => [$p->id => self::productLabel($p)])->all(),
            default => [],
        };
    }

    public static function destinationLabel(?string $type, mixed $id): ?string
    {
        if (! $id) {
            return null;
        }

        return match ($type) {
            StartupAdvertisement::TYPE_STORE => ($s = Store::withTrashed()->find($id)) ? self::storeLabel($s) : null,
            StartupAdvertisement::TYPE_PRODUCT => ($p = Product::withTrashed()->with('store')->find($id)) ? self::productLabel($p) : null,
            default => null,
        };
    }

    protected static function storeLabel(Store $store): string
    {
        return $store->name.' (#'.$store->id.')';
    }

    protected static function productLabel(Product $product): string
    {
        return $product->name.' — '.($product->store?->name ?? '?').' (#'.$product->id.')';
    }

    /** A destination is valid only while it exists and is active. */
    public static function destinationIsValid(?string $type, mixed $id): bool
    {
        if (! is_numeric($id)) {
            return false;
        }

        return match ($type) {
            StartupAdvertisement::TYPE_STORE => Store::query()->whereKey((int) $id)->where('is_active', true)->exists(),
            StartupAdvertisement::TYPE_PRODUCT => Product::query()->whereKey((int) $id)->where('is_active', true)
                ->whereHas('store', fn ($s) => $s->where('is_active', true))->exists(),
            default => false,
        };
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('admin.startup_ads.content'))->columnSpanFull()->schema([
                OptimizedImageUpload::apply(FileUpload::make('image'), 'advertisement')->label(__('admin.fields.image'))->disk('public')
                    ->directory('advertisements')->image()->imagePreviewHeight('220')
                    ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                    ->maxSize(4096)->required()
                    ->helperText(__('admin.startup_ads.image_help')),
                Grid::make(2)->schema([
                    Select::make('destination_type')->label(__('admin.startup_ads.destination_type'))
                        ->options(fn () => self::typeOptions())->required()->native(false)
                        ->in(StartupAdvertisement::TYPES)
                        ->live()->afterStateUpdated(fn (Set $set) => $set('destination_id', null)),
                    Select::make('destination_id')->label(__('admin.startup_ads.destination'))
                        ->searchable()->required()
                        ->disabled(fn (Get $get) => blank($get('destination_type')))
                        ->getSearchResultsUsing(fn (string $search, Get $get) => self::searchDestinations($get('destination_type'), $search))
                        ->options(fn (Get $get) => self::searchDestinations($get('destination_type'), ''))
                        ->getOptionLabelUsing(fn ($value, Get $get) => self::destinationLabel($get('destination_type'), $value))
                        ->rule(fn (Get $get) => function (string $attribute, $value, \Closure $fail) use ($get) {
                            if (! self::destinationIsValid($get('destination_type'), $value)) {
                                $fail(__('admin.startup_ads.invalid_destination'));
                            }
                        })
                        ->helperText(__('admin.startup_ads.destination_help')),
                ]),
                Grid::make(3)->schema([
                    TextInput::make('priority')->label(__('admin.startup_ads.priority'))
                        ->integer()->minValue(0)->maxValue(1000000)->default(0)->required()
                        ->helperText(__('admin.startup_ads.priority_help')),
                    DateTimePicker::make('starts_at')->label(__('admin.fields.starts_at'))->seconds(false),
                    DateTimePicker::make('ends_at')->label(__('admin.fields.ends_at'))->seconds(false)->after('starts_at'),
                ]),
                Toggle::make('is_active')->label(__('admin.fields.is_active'))->default(true),
            ]),
        ]);
    }

    /** Status for the table: active / scheduled / expired / inactive. */
    public static function statusOf(StartupAdvertisement $ad): string
    {
        return match (true) {
            ! $ad->is_active => 'inactive',
            $ad->ends_at !== null && $ad->ends_at->lte(now()) => 'expired',
            $ad->starts_at !== null && $ad->starts_at->gt(now()) => 'scheduled',
            default => 'active',
        };
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            ImageColumn::make('image')->label(__('admin.fields.image'))->disk('public')->height(56)->width(110),
            TextColumn::make('destination_type')->label(__('admin.startup_ads.destination_type'))->badge()
                ->formatStateUsing(fn ($state) => self::typeOptions()[$state] ?? $state),
            TextColumn::make('destination_id')->label(__('admin.startup_ads.destination'))->wrap()
                ->formatStateUsing(fn ($state, StartupAdvertisement $record) => self::destinationLabel($record->destination_type, $state) ?? __('admin.startup_ads.missing_destination'))
                ->searchable(query: fn (Builder $query, string $search) => $query->where(fn ($w) => $w
                    ->where(fn ($s) => $s->where('destination_type', StartupAdvertisement::TYPE_STORE)
                        ->whereIn('destination_id', Store::query()->where(fn ($q) => JsonSearch::apply($q, 'name', $search))->select('id')))
                    ->orWhere(fn ($p) => $p->where('destination_type', StartupAdvertisement::TYPE_PRODUCT)
                        ->whereIn('destination_id', Product::query()->where(fn ($q) => JsonSearch::apply($q, 'name', $search))->select('id'))))),
            TextColumn::make('priority')->label(__('admin.startup_ads.priority'))->sortable(),
            TextColumn::make('status')->label(__('admin.fields.status'))->badge()
                ->state(fn (StartupAdvertisement $record) => self::statusOf($record))
                ->formatStateUsing(fn ($state) => __('admin.startup_ads.status.'.$state))
                ->color(fn ($state) => match ($state) {
                    'active' => 'success', 'scheduled' => 'info', 'expired' => 'warning', default => 'gray'
                }),
            TextColumn::make('starts_at')->label(__('admin.fields.starts_at'))->dateTime()->toggleable(),
            TextColumn::make('ends_at')->label(__('admin.fields.ends_at'))->dateTime()->toggleable(),
        ])
            ->filters([
                TernaryFilter::make('is_active')->label(__('admin.fields.is_active')),
                SelectFilter::make('destination_type')->label(__('admin.startup_ads.destination_type'))->options(fn () => self::typeOptions()),
                TrashedFilter::make(),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
                Action::make('activate')->label(__('admin.startup_ads.activate'))->icon('heroicon-o-play')->color('success')
                    ->visible(fn (StartupAdvertisement $record) => ! $record->is_active && ! $record->trashed() && static::canEdit($record))
                    ->requiresConfirmation()
                    ->action(fn (StartupAdvertisement $record) => $record->update(['is_active' => true])),
                Action::make('deactivate')->label(__('admin.startup_ads.deactivate'))->icon('heroicon-o-pause')->color('gray')
                    ->visible(fn (StartupAdvertisement $record) => $record->is_active && ! $record->trashed() && static::canEdit($record))
                    ->requiresConfirmation()
                    ->action(fn (StartupAdvertisement $record) => $record->update(['is_active' => false])),
                DeleteAction::make(),
                RestoreAction::make(),
            ])
            ->defaultSort(fn (Builder $query) => $query->orderBy('priority')->orderBy('id'));
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withoutGlobalScopes([SoftDeletingScope::class]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageStartupAdvertisements::route('/')];
    }
}
