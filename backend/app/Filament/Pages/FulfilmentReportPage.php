<?php

namespace App\Filament\Pages;

use App\Enums\OrderStatus;
use App\Models\Branch;
use App\Models\Driver;
use App\Models\Order;
use App\Models\OrderFulfilment;
use App\Models\Store;
use App\Services\Fulfilment\FulfilmentReport;
use App\Support\Auth\AdminPermissions;
use App\Support\Time\AdminTimezone;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Computed;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * WAFFRLI (2026-12-26, phase 6) — store, preparation and pickup reports
 * (App\Services\Fulfilment\FulfilmentReport). Requires `fulfilment.reports`.
 */
class FulfilmentReportPage extends Page
{
    use WithPagination;

    public const MAX_DAYS = 366;

    protected static string|\UnitEnum|null $navigationGroup = 'operations';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar-square';

    protected static ?int $navigationSort = 95;

    protected static ?string $slug = 'preparation-reports';

    protected string $view = 'filament.pages.fulfilment-report';

    /** @var array<string, mixed> */
    public array $data = [];

    public string $dimension = 'store';

    public static function canAccess(): bool
    {
        return AdminPermissions::currentAllows('fulfilment.reports');
    }

    public static function getNavigationLabel(): string
    {
        return __('fulfilment.report.title');
    }

    public function getTitle(): string
    {
        return __('fulfilment.report.title');
    }

    public function getSubheading(): ?string
    {
        return __('fulfilment.report.help');
    }

    public function mount(): void
    {
        $today = AdminTimezone::local(now());
        $this->form->fill(['from' => $today->copy()->subDays(29)->toDateString(), 'until' => $today->toDateString()]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            // Closed until opened, like every table filter panel; the header keeps the chosen days visible.
            Section::make(__('admin.table.filters'))->icon('heroicon-o-funnel')->collapsible()->collapsed()
                ->description(fn () => implode(' — ', array_filter([$this->day($this->data['from'] ?? null), $this->day($this->data['until'] ?? null)])))
                ->columns(['default' => 2, 'md' => 4])->schema([
                    DatePicker::make('from')->label(__('admin.fields.from'))->required()->live(),
                    DatePicker::make('until')->label(__('admin.fields.until'))->required()->live(),
                    Select::make('store_id')->label(__('admin.resources.store.singular'))->searchable()->live()
                        ->options(fn () => Store::query()->get(['id', 'name'])->mapWithKeys(fn (Store $s) => [$s->id => $s->name])->all())
                        ->afterStateUpdated(fn ($set) => $set('branch_id', null)),
                    Select::make('branch_id')->label(__('admin.fields.branch'))->searchable()->live()
                        ->options(fn (Get $get) => Branch::query()->with('store:id,name')->when($get('store_id'), fn ($q, $id) => $q->where('store_id', $id))->get(['id', 'name', 'store_id'])
                            ->mapWithKeys(fn (Branch $b) => [$b->id => $get('store_id') ? $b->name : $b->store?->name.' · '.$b->name])->all()),
                    Select::make('driver_id')->label(__('admin.table.driver'))->searchable()->live()->options(fn () => Driver::query()->orderBy('name')->pluck('name', 'id')->all()),
                    Select::make('mode')->label(__('fulfilment.admin.processing_mode'))->live()
                        ->options([OrderFulfilment::MODE_APP => __('fulfilment.modes.app'), OrderFulfilment::MODE_MANUAL => __('fulfilment.modes.manual')]),
                    Select::make('method')->label(__('admin.pickup.method'))->live()
                        ->options([Order::METHOD_DELIVERY => __('fulfilment.fulfillment_methods.delivery'), Order::METHOD_PICKUP => __('fulfilment.fulfillment_methods.pickup')]),
                    Select::make('statuses')->label(__('admin.fields.status'))->multiple()->live()
                        ->options(collect(OrderStatus::cases())->reject(fn (OrderStatus $s) => $s === OrderStatus::Pending)->mapWithKeys(fn (OrderStatus $s) => [$s->value => $s->label()])->all()),
                ]),
        ]);
    }

    public function updatedData(): void
    {
        $this->resetPage();
    }

    public function showBy(string $dimension): void
    {
        $this->dimension = in_array($dimension, FulfilmentReport::DIMENSIONS, true) ? $dimension : 'store';
        $this->resetPage();
    }

    /** The chosen days are the administrator's local days, both included; never more than a year. */
    protected function report(): FulfilmentReport
    {
        $data = $this->data;
        $until = $this->day($data['until'] ?? null) ?? AdminTimezone::local(now())->toDateString();
        $from = $this->day($data['from'] ?? null) ?? $until;
        $earliest = Carbon::parse($until)->subDays(self::MAX_DAYS - 1)->toDateString();
        $statuses = array_values(array_intersect(array_column(OrderStatus::cases(), 'value'), (array) ($data['statuses'] ?? [])));

        return new FulfilmentReport([
            'from' => AdminTimezone::dayStartUtc(max($earliest, min($from, $until))), 'until' => AdminTimezone::dayEndUtc($until),
            'store_id' => (int) ($data['store_id'] ?? 0) ?: null, 'branch_id' => (int) ($data['branch_id'] ?? 0) ?: null, 'driver_id' => (int) ($data['driver_id'] ?? 0) ?: null,
            'mode' => in_array($data['mode'] ?? null, [OrderFulfilment::MODE_APP, OrderFulfilment::MODE_MANUAL], true) ? $data['mode'] : null,
            'method' => in_array($data['method'] ?? null, [Order::METHOD_DELIVERY, Order::METHOD_PICKUP], true) ? $data['method'] : null,
            'statuses' => $statuses ?: null,
        ]);
    }

    private function day(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}/', $value) && strtotime(substr($value, 0, 10)) !== false ? substr($value, 0, 10) : null;
    }

    /** @return array<string, mixed> */
    #[Computed]
    public function summary(): array
    {
        $report = $this->report();

        return $report->summary() + ['cancellations' => $report->cancellations(), 'issues' => $report->issues()];
    }

    #[Computed]
    public function breakdown(): LengthAwarePaginator
    {
        return $this->report()->breakdown($this->dimension, page: $this->getPage());
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('export')->label(__('fulfilment.report.export'))->icon('heroicon-m-arrow-down-tray')->color('gray')
                ->action(function (): ?StreamedResponse {
                    $report = $this->report();
                    if ($report->count() > FulfilmentReport::EXPORT_LIMIT) {
                        Notification::make()->title(__('fulfilment.report.too_many', ['limit' => number_format(FulfilmentReport::EXPORT_LIMIT)]))->warning()->send();

                        return null;
                    }

                    return response()->streamDownload(fn () => $report->export(function (string $chunk): void {
                        echo $chunk;
                    }), 'waffrli-preparation-'.$this->day($this->data['from'] ?? null).'-'.$this->day($this->data['until'] ?? null).'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
                }),
        ];
    }

    /** "1 h 05 min", "7.5 min", "40 s"; a dash when nothing could be measured. */
    public static function duration(?float $seconds): string
    {
        return match (true) {
            $seconds === null => '—',
            abs($seconds) < 60 => __('fulfilment.report.seconds', ['count' => (int) round($seconds)]),
            abs($seconds) < 3600 => __('fulfilment.report.minutes', ['count' => round($seconds / 60, 1)]),
            default => __('fulfilment.report.hours', ['hours' => intdiv((int) round($seconds), 3600), 'minutes' => str_pad((string) intdiv((int) round($seconds) % 3600, 60), 2, '0', STR_PAD_LEFT)]),
        };
    }

    public static function rate(int $count, int $of): string
    {
        return $of === 0 ? '—' : round($count * 100 / $of, 1).'%';
    }
}
