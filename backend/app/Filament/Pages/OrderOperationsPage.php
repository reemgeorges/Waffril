<?php

namespace App\Filament\Pages;

use App\Enums\FulfilmentState;
use App\Enums\OrderStatus;
use App\Filament\Concerns\RefreshesOnOrderEvents;
use App\Filament\Resources\Orders\Concerns\OrderWorkflowActions;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Support\DateRangeFilter;
use App\Filament\Support\RowActions;
use App\Models\Branch;
use App\Models\Driver;
use App\Models\Order;
use App\Models\OrderFulfilment;
use App\Models\Store;
use App\Services\Fulfilment\OperationsBoard;
use App\Support\Auth\AdminPermissions;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;

/**
 * WAFFRLI (2026-12-26, phase 6) — order operations center: every order in
 * progress, grouped by what has to be done (OperationsBoard), with its
 * deadlines, driver, problems and actions.
 *
 * Live: the panel's realtime listener re-renders the page after every order
 * change (and polls only while the socket is down). Countdowns run in the
 * browser from the server's remaining seconds; the moment a deadline passes
 * the server's sweep opens the alert, which refreshes the page by itself.
 *
 * Reading needs `orders.view`; each action has its own permission.
 */
class OrderOperationsPage extends Page implements HasTable
{
    use InteractsWithTable;
    use OrderWorkflowActions;
    use RefreshesOnOrderEvents;

    protected static string|\UnitEnum|null $navigationGroup = 'operations';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-queue-list';

    protected static ?int $navigationSort = 5;

    protected static ?string $slug = 'order-operations';

    protected string $view = 'filament.pages.order-operations';

    #[Url(as: 'group')]
    public string $group = 'all';

    public static function canAccess(): bool
    {
        return AdminPermissions::currentAllows('orders.view');
    }

    public static function getNavigationLabel(): string
    {
        return __('fulfilment.admin.operations_title');
    }

    public function getTitle(): string
    {
        return __('fulfilment.admin.operations_title');
    }

    public function getSubheading(): ?string
    {
        return __('fulfilment.admin.operations_help');
    }

    public static function getNavigationBadge(): ?string
    {
        $count = app(OperationsBoard::class)->group('intervention')->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): string|array|null
    {
        return 'danger';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return __('fulfilment.admin.groups.intervention');
    }

    public function mount(): void
    {
        $this->group = $this->validGroup($this->group);
    }

    public function showGroup(string $group): void
    {
        $this->group = $this->validGroup($group);
        $this->resetPage();
    }

    private function validGroup(string $group): string
    {
        return isset(OperationsBoard::GROUPS[$group]) ? $group : 'all';
    }

    /** @return array<string, int> */
    #[Computed]
    public function counts(): array
    {
        return app(OperationsBoard::class)->counts();
    }

    public function table(Table $table): Table
    {
        $board = app(OperationsBoard::class);

        return $table
            ->query(fn () => $board->sorted($board->group($this->validGroup($this->group)))->with([...OperationsBoard::WITH, ...OperationsBoard::eagerLoads()]))
            ->heading(fn () => __('fulfilment.admin.groups.'.$this->validGroup($this->group)))
            ->description(fn () => __('fulfilment.admin.group_help.'.$this->validGroup($this->group)))
            ->columns([
                TextColumn::make('order_number')->label(__('admin.fields.order_number'))->searchable(['orders.order_number'])->weight(FontWeight::SemiBold)
                    ->url(fn (Order $record) => OrderResource::getUrl('view', ['record' => $record]))
                    ->description(fn (Order $record) => $record->status->label().' · '.$record->created_at?->diffForHumans(short: true)),
                TextColumn::make('store_branch')->label(__('fulfilment.admin.store_branch'))
                    ->state(fn (Order $record) => $record->branch?->store?->name)->description(fn (Order $record) => $record->branch?->name),
                TextColumn::make('operational_state')->label(__('fulfilment.admin.operational_state'))->badge()
                    ->state(fn (Order $record) => $record->fulfilment?->state->value ?? ($record->status === OrderStatus::Pending ? 'review' : 'untracked'))
                    ->formatStateUsing(fn (string $state) => FulfilmentState::tryFrom($state)?->label() ?? __('fulfilment.admin.'.$state))
                    ->color(fn (string $state) => FulfilmentState::tryFrom($state)?->color() ?? 'gray')
                    ->description(fn (Order $record) => ($record->fulfilment ? __('fulfilment.modes.'.$record->fulfilment->processing_mode).' · ' : '')
                        .__('fulfilment.admin.next_by', ['who' => __('fulfilment.actors.'.OperationsBoard::responsible($record))])),
                ViewColumn::make('timing')->label(__('fulfilment.admin.timing'))->view('filament.operations.timing'),
                ViewColumn::make('driver_state')->label(__('admin.table.driver'))->view('filament.operations.driver'),
                ViewColumn::make('alerts')->label(__('fulfilment.admin.alerts'))->view('filament.operations.alerts'),
            ])
            ->filters([
                SelectFilter::make('store')->label(__('admin.resources.store.singular'))->searchable()
                    ->options(fn () => Store::query()->get(['id', 'name'])->mapWithKeys(fn (Store $s) => [$s->id => $s->name])->all())
                    ->query(fn (Builder $query, array $data) => $query->when($data['value'] ?? null, fn (Builder $q, $id) => $q
                        ->whereIn('orders.branch_id', Branch::query()->withTrashed()->select('id')->where('store_id', $id)))),
                SelectFilter::make('branch')->label(__('admin.fields.branch'))->searchable()
                    ->options(fn () => Branch::query()->with('store:id,name')->get(['id', 'name', 'store_id'])->mapWithKeys(fn (Branch $b) => [$b->id => $b->store?->name.' · '.$b->name])->all())
                    ->query(fn (Builder $query, array $data) => $query->when($data['value'] ?? null, fn (Builder $q, $id) => $q->where('orders.branch_id', $id))),
                SelectFilter::make('driver')->label(__('admin.table.driver'))->searchable()
                    ->options(fn () => Driver::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->query(fn (Builder $query, array $data) => $query->when($data['value'] ?? null, fn (Builder $q, $id) => $q->where('orders.driver_id', $id))),
                SelectFilter::make('state')->label(__('fulfilment.admin.operational_state'))->multiple()
                    ->options(collect(FulfilmentState::open())->push(FulfilmentState::Collected->value)->mapWithKeys(fn (string $s) => [$s => FulfilmentState::from($s)->label()])->all())
                    ->query(fn (Builder $query, array $data) => $query->when($data['values'] ?? null, fn (Builder $q, $values) => $q->whereIn('order_fulfilments.state', $values))),
                SelectFilter::make('order_status')->label(__('admin.fields.status'))->multiple()
                    ->options(collect([OrderStatus::Pending, OrderStatus::Accepted, ...OrderStatus::onTheRoadCases()])->mapWithKeys(fn (OrderStatus $s) => [$s->value => $s->label()])->all())
                    ->query(fn (Builder $query, array $data) => $query->when($data['values'] ?? null, fn (Builder $q, $values) => $q->whereIn('orders.status', $values))),
                SelectFilter::make('mode')->label(__('fulfilment.admin.processing_mode'))
                    ->options([OrderFulfilment::MODE_APP => __('fulfilment.modes.app'), OrderFulfilment::MODE_MANUAL => __('fulfilment.modes.manual')])
                    ->query(fn (Builder $query, array $data) => $query->when($data['value'] ?? null, fn (Builder $q, $mode) => $q->where('order_fulfilments.processing_mode', $mode))),
                TernaryFilter::make('overdue')->label(__('fulfilment.admin.groups.overdue'))->queries(
                    true: fn (Builder $q) => $q->where('order_fulfilments.state', FulfilmentState::Preparing->value)->where('order_fulfilments.current_ready_at', '<=', now()),
                    false: fn (Builder $q) => $q->where(fn (Builder $q) => $q->whereNull('order_fulfilments.id')->orWhere('order_fulfilments.state', '!=', FulfilmentState::Preparing->value)->orWhere('order_fulfilments.current_ready_at', '>', now())),
                    blank: fn (Builder $q) => $q),
                TernaryFilter::make('intervention')->label(__('fulfilment.admin.has_alert'))->queries(
                    true: fn (Builder $q) => $q->whereHas('operationalAlerts', fn (Builder $q) => $q->whereNull('resolved_at')),
                    false: fn (Builder $q) => $q->whereDoesntHave('operationalAlerts', fn (Builder $q) => $q->whereNull('resolved_at')),
                    blank: fn (Builder $q) => $q),
                DateRangeFilter::make('created_between', 'orders.created_at', __('admin.fields.created_at')),
            ])
            ->recordActions([
                RowActions::primary($this->acceptAction()),
                RowActions::primary($this->confirmOnBehalfAction()),
                RowActions::primary($this->resolveIssueAction()),
                RowActions::primary($this->markReadyAction()),
                RowActions::primary($this->assignAction()),
                RowActions::primary($this->sendOfferAction()),
                RowActions::more([
                    Action::make('open')->label(__('admin.table.view_order'))->icon('heroicon-m-eye')->url(fn (Order $record) => OrderResource::getUrl('view', ['record' => $record])),
                    $this->changeEstimateAction(), $this->adviceAction(),
                    $this->restartDispatchAction(), $this->withdrawOfferAction(), $this->forceAssignAction(), $this->unassignAction(),
                    $this->authorizePickupAction(), $this->takeOverAction(), $this->cancelAction(),
                ]),
            ])
            ->emptyStateHeading(__('fulfilment.admin.nothing_here'))
            ->emptyStateIcon('heroicon-o-check-circle')
            ->paginated([10, 25, 50])->defaultPaginationPageOption(25);
    }
}
