<?php

namespace App\Filament\Resources\Orders\Concerns;

use App\Enums\FulfilmentState;
use App\Enums\OrderStatus;
use App\Filament\Resources\Orders\Support\PreparationFields;
use App\Filament\Support\BusinessAction;
use App\Filament\Support\Fields;
use App\Models\DeliveryOffer;
use App\Models\Driver;
use App\Models\Order;
use App\Models\OrderCancellation;
use App\Models\OrderFulfilment;
use App\Models\OrderStatusHistory;
use App\Services\Delivery\DeliveryOfferService;
use App\Services\Driver\DriverRecommendationService;
use App\Services\Driver\RestaurantPaymentClaimService;
use App\Services\Driver\RestaurantPaymentHoldService;
use App\Services\Fulfilment\DispatchAdvisor;
use App\Services\Fulfilment\FulfilmentService;
use App\Services\Order\OrderAdminService;
use App\Services\Order\PickupService;
use App\Services\StoreApp\StoreAppAccess;
use App\Support\Auth\AdminPermissions;
use App\Support\Fulfilment\FulfilmentPolicy;
use App\Support\Time\AdminTimezone;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * WAFFRLI (2026-12-26, phase 6) — the order workflow actions, shared by the
 * order page and the operations center (moved unchanged from ViewOrder,
 * except approval, which now asks for the preparation time of a manual
 * store). Every action calls the services, which enforce permissions,
 * transitions and financial caps; the visibility rules here only hide
 * actions that cannot apply.
 */
trait OrderWorkflowActions
{
    protected function service(): OrderAdminService
    {
        return app(OrderAdminService::class);
    }

    protected function offers(): DeliveryOfferService
    {
        return app(DeliveryOfferService::class);
    }

    protected function hasPendingOffer(Order $record): bool
    {
        return $record->relationLoaded('pendingDeliveryOffer') ? $record->pendingDeliveryOffer !== null
            : DeliveryOffer::query()->where('pending_order_marker', $record->id)->exists();
    }

    /** Pages that show one order re-read it; lists only re-render. */
    protected function afterWorkflowAction(mixed $result = null): mixed
    {
        return $result;
    }

    protected function fulfilments(): FulfilmentService
    {
        return app(FulfilmentService::class);
    }

    /** Road travel times to the store and the recommended dispatch moment (advice only). */
    protected function adviceComponent(Order $record): View
    {
        return View::make('filament.orders.dispatch-advice')
            ->visible(fn () => $record->fulfilment !== null && in_array($record->status, [OrderStatus::Accepted, OrderStatus::Assigned], true))
            ->viewData(fn () => ['advice' => app(DispatchAdvisor::class)->advise($record, $record->fulfilment), 'order' => $record]);
    }

    protected function adviceAction(): Action
    {
        return Action::make('dispatchAdvice')->label(__('fulfilment.admin.advice'))->icon('heroicon-o-map')->color('gray')
            ->visible(fn (Order $record) => ! $record->isPickup() && $record->fulfilment !== null && $record->fulfilment->state->isOpen()
                && in_array($record->status, [OrderStatus::Accepted, OrderStatus::Assigned], true) && AdminPermissions::currentAllows('orders.assign'))
            ->modalHeading(fn (Order $record) => __('fulfilment.admin.advice').' · '.$record->order_number)->modalWidth('3xl')->modalSubmitAction(false)
            ->modalCancelActionLabel(__('fulfilment.admin.close'))
            ->schema(fn (Order $record) => [$this->adviceComponent($record)]);
    }

    /** After the deadline, a rejection or a takeover; before the deadline an audited emergency override. */
    protected function confirmOnBehalfAction(): Action
    {
        $free = fn (Order $record) => $record->fulfilment->isPastDeadline() || $record->fulfilment->taken_over_at !== null;

        return Action::make('confirmOnBehalf')->label(__('fulfilment.admin.confirm_on_behalf'))->icon('heroicon-o-check-badge')
            ->color(fn (Order $record) => $free($record) ? 'success' : 'warning')
            ->visible(fn (Order $record) => $record->status === OrderStatus::Pending
                && in_array($record->fulfilment?->state, [FulfilmentState::AwaitingStore, FulfilmentState::Issue], true)
                && AdminPermissions::currentAllows('fulfilment.manage')
                && ($free($record) || $record->fulfilment->state === FulfilmentState::Issue || AdminPermissions::currentAllows('fulfilment.override')))
            ->modalDescription(fn (Order $record) => match (true) {
                $record->fulfilment->state === FulfilmentState::Issue => __('fulfilment.admin.confirm_after_rejection_help'),
                $free($record) => __('fulfilment.admin.confirm_after_timeout_help'),
                default => __('fulfilment.admin.confirm_override_help', ['at' => AdminTimezone::format($record->fulfilment->confirmation_deadline_at, 'H:i:s')]),
            })
            ->schema(fn (Order $record) => [
                PreparationFields::minutes(FulfilmentPolicy::defaultMinutes($record->branch)),
                PreparationFields::reason(required: ! $free($record)),
            ])
            ->requiresConfirmation()
            ->action(fn (Order $record, array $data) => $this->afterWorkflowAction(BusinessAction::run(
                fn ($admin) => $this->fulfilments()->confirmOnBehalf($record, $admin, (int) $data['preparation_minutes'], $data['reason'] ?? null))));
    }

    protected function changeEstimateAction(): Action
    {
        return Action::make('changeEstimate')->label(__('fulfilment.admin.change_estimate'))->icon('heroicon-o-clock')->color('gray')
            ->visible(fn (Order $record) => $record->fulfilment?->state === FulfilmentState::Preparing && AdminPermissions::currentAllows('fulfilment.manage'))
            ->modalDescription(fn (Order $record) => __('fulfilment.admin.current_estimate', ['at' => AdminTimezone::format($record->fulfilment->current_ready_at, 'H:i')]))
            ->schema(fn (Order $record) => [
                // The estimate this form was opened on; a newer change is never overwritten silently.
                Hidden::make('revision')->default((int) $record->fulfilment->revision),
                ToggleButtons::make('mode')->label(__('fulfilment.admin.estimate_mode'))->inline()->required()->default(FulfilmentService::ESTIMATE_ADD)
                    ->options([FulfilmentService::ESTIMATE_ADD => __('fulfilment.admin.estimate_add'), FulfilmentService::ESTIMATE_REMAINING => __('fulfilment.admin.estimate_remaining')]),
                TextInput::make('minutes')->label(__('fulfilment.admin.minutes'))->integer()->minValue(1)->maxValue(FulfilmentPolicy::max())->required()->default(10)
                    ->datalist(FulfilmentPolicy::QUICK_EXTENSIONS),
                PreparationFields::reason(required: false)->helperText(__('fulfilment.admin.estimate_reason_help')),
            ])
            ->action(fn (Order $record, array $data) => $this->afterWorkflowAction(BusinessAction::run(
                fn ($admin) => $this->fulfilments()->changeEstimateByAdmin($record, $admin, $data['mode'], (int) $data['minutes'], $data['reason'] ?? null, (int) $data['revision']))));
    }

    protected function markReadyAction(): Action
    {
        return Action::make('markReady')->label(__('fulfilment.admin.mark_ready'))->icon('heroicon-o-shopping-bag')->color('success')
            ->visible(fn (Order $record) => $record->fulfilment?->state === FulfilmentState::Preparing && AdminPermissions::currentAllows('fulfilment.manage'))
            ->modalDescription(fn (Order $record) => $record->fulfilment->isStoreManaged() ? __('fulfilment.admin.mark_ready_app_help') : __('fulfilment.admin.mark_ready_help'))
            ->schema(fn (Order $record) => $record->fulfilment->isStoreManaged() ? [PreparationFields::reason()] : [])
            ->requiresConfirmation()
            ->action(fn (Order $record, array $data) => $this->afterWorkflowAction(BusinessAction::run(
                fn ($admin) => $this->fulfilments()->markReadyByAdmin($record, $admin, $data['reason'] ?? null))));
    }

    protected function resolveIssueAction(): Action
    {
        $rejected = fn (Order $record) => $record->fulfilment?->state === FulfilmentState::Issue;

        return Action::make('resolveIssue')->label(fn (Order $record) => $rejected($record) ? __('fulfilment.admin.reconfirm') : __('fulfilment.admin.resolve_issue'))
            ->icon('heroicon-o-chat-bubble-left-right')->color('warning')
            ->visible(fn (Order $record) => $record->openIssue !== null && $record->fulfilment?->state->isOpen() && AdminPermissions::currentAllows('fulfilment.manage')
                && (! $rejected($record) || $record->fulfilment->isStoreManaged()))
            ->modalDescription(fn (Order $record) => $rejected($record) ? __('fulfilment.admin.reconfirm_help') : __('fulfilment.admin.resolve_issue_help'))
            ->schema(fn (Order $record) => [
                View::make('filament.orders.issue')->viewData(['issue' => $record->openIssue, 'order' => $record]),
                Textarea::make('note')->label(__('fulfilment.admin.agreed'))->required()->minLength(5)->maxLength(500),
            ])
            ->action(fn (Order $record, array $data) => $this->afterWorkflowAction(BusinessAction::run(
                fn ($admin) => $this->fulfilments()->resolveIssue($record, $admin, (string) $data['note']))));
    }

    /** The store cannot, or must not, act on this order any more. */
    protected function takeOverAction(): Action
    {
        return Action::make('takeOver')->label(__('fulfilment.admin.take_over'))->icon('heroicon-o-hand-raised')->color('danger')
            ->visible(fn (Order $record) => $record->fulfilment !== null && $record->fulfilment->state->isOpen() && $record->fulfilment->isStoreManaged()
                && (AdminPermissions::currentAllows('fulfilment.override')
                    || (AdminPermissions::currentAllows('fulfilment.manage') && $record->operationalAlerts->contains(fn ($a) => $a->resolved_at === null && $a->type === 'app_unavailable'))))
            ->modalDescription(__('fulfilment.admin.take_over_help'))
            ->schema([PreparationFields::reason()])
            ->requiresConfirmation()
            ->action(fn (Order $record, array $data) => $this->afterWorkflowAction(BusinessAction::run(
                fn ($admin) => $this->fulfilments()->takeOver($record, $admin, (string) $data['reason']))));
    }

    /** The driver is at the counter, the food is ready, but the store did not press "ready". */
    protected function authorizePickupAction(): Action
    {
        return Action::make('authorizePickup')->label(__('fulfilment.admin.authorize_pickup'))->icon('heroicon-o-lock-open')->color('warning')
            ->visible(fn (Order $record) => $record->status === OrderStatus::Assigned && $record->fulfilment?->state === FulfilmentState::Preparing
                && $record->fulfilment->isStoreManaged() && $record->fulfilment->pickup_authorized_at === null && AdminPermissions::currentAllows('fulfilment.override'))
            ->modalDescription(__('fulfilment.admin.authorize_pickup_help'))
            ->schema([PreparationFields::reason()])
            ->requiresConfirmation()
            ->action(fn (Order $record, array $data) => $this->afterWorkflowAction(BusinessAction::run(
                fn ($admin) => $this->fulfilments()->authorizePickup($record, $admin, (string) $data['reason']))));
    }

    /**
     * Self-pickup: the customer is at the counter. With their code the
     * administrator hands over; without it (or before "ready") it is an
     * exceptional, audited handover with a written reason.
     */
    protected function handOverAction(): Action
    {
        $ready = fn (Order $record) => $record->fulfilment?->state === FulfilmentState::Ready;
        $override = fn () => AdminPermissions::currentAllows('fulfilment.override');

        return Action::make('handOver')->label(__('admin.pickup.hand_over'))->icon('heroicon-o-hand-thumb-up')->color('success')
            ->visible(fn (Order $record) => $record->isPickup() && $record->status === OrderStatus::Accepted && AdminPermissions::currentAllows('fulfilment.manage')
                && ($ready($record) || ($override() && $record->fulfilment?->state === FulfilmentState::Preparing)))
            ->modalDescription(fn (Order $record) => $ready($record) ? __('admin.pickup.hand_over_help') : __('admin.pickup.not_ready_help'))
            ->schema(fn (Order $record) => [
                Toggle::make('without_code')->label(__('admin.pickup.without_code'))->helperText(__('admin.pickup.without_code_help'))->live()
                    ->default(! $ready($record))->disabled(! $ready($record))->dehydrated()->visible($override),
                TextInput::make('code')->label(__('admin.pickup.code'))->required()->maxLength(12)->autocomplete(false)
                    ->extraInputAttributes(['dir' => 'ltr', 'inputmode' => 'numeric'])->visible(fn (Get $get) => ! $get('without_code')),
                PreparationFields::reason()->visible(fn (Get $get) => (bool) $get('without_code')),
                Toggle::make('cash_received')->accepted()
                    ->label(__('admin.pickup.cash_received', ['amount' => Fields::formatMoney((string) PickupService::outstanding($record), $record->currency)]))
                    ->visible(PickupService::outstanding($record)->isPositive()),
            ])
            ->action(fn (Order $record, array $data) => $this->afterWorkflowAction(BusinessAction::run(
                fn ($admin) => $this->fulfilments()->handOverByAdmin($record, $admin, ($data['without_code'] ?? false) ? null : ($data['code'] ?? null), $data['reason'] ?? null, (bool) ($data['cash_received'] ?? false)))));
    }

    /**
     * Administrative approval (phase 6). A manual store is confirmed in the
     * same step, so its preparation time is asked for; an application store
     * receives the request and its confirmation time starts.
     */
    protected function acceptAction(): Action
    {
        $mode = fn (Order $record) => $record->branch !== null ? app(StoreAppAccess::class)->modeFor($record->branch) : ['mode' => OrderFulfilment::MODE_MANUAL, 'reason' => 'branch_disabled'];
        $manual = fn (Order $record) => $mode($record)['mode'] === OrderFulfilment::MODE_MANUAL;

        return Action::make('accept')->label(__('admin.orders.accept'))
            ->modalSubmitActionLabel(fn (Order $record) => $manual($record) ? __('admin.orders.accept') : __('fulfilment.admin.approve_send'))
            ->icon('heroicon-o-check')->color('success')
            ->visible(fn (Order $record) => $record->status === OrderStatus::Pending && $record->fulfilment === null && AdminPermissions::currentAllows('orders.accept'))
            ->modalDescription(fn (Order $record) => ($opens = $this->service()->acceptanceOpensAt($record))
                ? __('admin.orders.scheduled_acceptance_opens', ['at' => AdminTimezone::format($opens, 'Y-m-d H:i:s')])
                : ($manual($record)
                    ? __('fulfilment.admin.approve_manual_help', ['reason' => __('fulfilment.mode_reasons.'.$mode($record)['reason'])])
                    : __('fulfilment.admin.approve_app_help', ['minutes' => FulfilmentPolicy::current()['confirmation_deadline_minutes']])))
            ->schema(fn (Order $record) => $manual($record) ? [PreparationFields::minutes(FulfilmentPolicy::defaultMinutes($record->branch))] : [])
            ->requiresConfirmation()
            ->action(fn (Order $record, array $data) => $this->afterWorkflowAction(BusinessAction::run(
                fn ($admin) => $this->service()->accept($record, $admin, isset($data['preparation_minutes']) ? (int) $data['preparation_minutes'] : null),
                $manual($record) ? null : __('fulfilment.admin.sent_to_store'))));
    }

    /** Driver phase 7.1: taking an order from a driver who may already have paid the restaurant asks for the answer. */
    protected function restaurantPaymentQuestion(Order $record): array
    {
        if (! RestaurantPaymentHoldService::needsAnswer($record)) {
            return [];
        }

        return [Radio::make('restaurant_payment')->label(__('admin.restaurant_payment_checks.question', ['driver' => $record->driver?->name]))->required()
            ->options([
                RestaurantPaymentHoldService::NOT_PAID => __('admin.restaurant_payment_checks.not_paid'),
                RestaurantPaymentHoldService::PAID => __('admin.restaurant_payment_checks.paid'),
                RestaurantPaymentHoldService::UNKNOWN => __('admin.restaurant_payment_checks.unknown'),
            ])
            ->helperText(__('admin.restaurant_payment_checks.question_help'))];
    }

    /** The previous driver did not pay: the current driver may pay again. */
    protected function clearRestaurantPaymentCheckAction(): Action
    {
        return Action::make('clearRestaurantPaymentCheck')->label(__('admin.restaurant_payment_checks.clear'))->icon('heroicon-o-lock-open')->color('warning')
            ->visible(fn (Order $record) => AdminPermissions::currentAllows('orders.assign') && $record->restaurantPayment === null
                && in_array($record->status, [OrderStatus::Accepted, ...OrderStatus::onTheRoadCases()], true) && RestaurantPaymentHoldService::openChecks($record)->isNotEmpty())
            ->modalDescription(fn (Order $record) => __('admin.restaurant_payment_checks.clear_help', ['driver' => RestaurantPaymentHoldService::openChecks($record)->map(fn ($check) => $check->driver?->name)->filter()->implode(', ')]))
            ->schema([Textarea::make('note')->label(__('admin.restaurant_payment_checks.clear_note'))->required()->maxLength(500)])
            ->action(fn (Order $record, array $data) => $this->afterWorkflowAction(BusinessAction::run(fn ($admin) => app(RestaurantPaymentHoldService::class)->clear($record, $admin, $data['note']))));
    }

    /** For a driver who paid and could not say so in the app: only a claim, decided under Finance. */
    protected function recordRestaurantPaymentAction(): Action
    {
        $drivers = fn (Order $record) => Driver::withTrashed()->whereIn('id', OrderStatusHistory::query()->where('order_id', $record->id)
            ->where('to_status', OrderStatus::Assigned->value)->whereNotNull('driver_id')->select('driver_id'))
            ->whereNotIn('id', $record->restaurantPaymentClaims()->select('driver_id'))
            ->whereNotIn('id', $record->restaurantPayment()->select('driver_id'))->pluck('name', 'id')->all();

        return Action::make('recordRestaurantPayment')->label(__('admin.restaurant_payment_checks.record'))->icon('heroicon-o-receipt-percent')->color('gray')
            ->visible(fn (Order $record) => $record->restaurant_payable_amount !== null
                && (AdminPermissions::currentAllows('settlements.manage') || AdminPermissions::currentAllows('orders.assign')) && $drivers($record) !== [])
            ->modalDescription(__('admin.restaurant_payment_checks.record_help'))
            ->schema(fn (Order $record) => [
                Select::make('driver_id')->label(__('admin.fields.driver'))->options($drivers($record))->required(),
                Textarea::make('note')->label(__('admin.fields.note'))->maxLength(500),
            ])
            ->action(fn (Order $record, array $data) => $this->afterWorkflowAction(BusinessAction::run(
                fn ($admin) => app(RestaurantPaymentClaimService::class)->recordForDriver($record, Driver::withTrashed()->findOrFail($data['driver_id']), $admin, $data['note'] ?? null))));
    }

    protected function unassignAction(): Action
    {
        return Action::make('unassign')->label(__('admin.orders.unassign'))->icon('heroicon-o-user-minus')->color('gray')
            ->visible(fn (Order $record) => $record->status === OrderStatus::Assigned && AdminPermissions::currentAllows('orders.assign'))
            ->requiresConfirmation()
            ->schema(fn (Order $record) => $this->restaurantPaymentQuestion($record))
            ->action(fn (Order $record, array $data) => BusinessAction::run(fn ($admin) => $this->service()->unassignDriver($record, $admin, $data['restaurant_payment'] ?? null)));
    }

    protected function assignAction(): Action
    {
        return Action::make('assign')->label(fn (Order $record) => $record->driver_id ? __('admin.orders.reassign') : __('admin.orders.assign'))
            ->icon('heroicon-o-truck')->color('primary')
            // Dispatch B4: while delivery offers are enabled, drivers accept offers instead.
            ->visible(fn (Order $record) => ! $record->isPickup() && ! DeliveryOfferService::enabled()
                && in_array($record->status, [OrderStatus::Accepted, OrderStatus::Assigned], true) && AdminPermissions::currentAllows('orders.assign'))
            ->schema(fn (Order $record) => [
                $this->adviceComponent($record),
                Select::make('driver_id')->label(__('admin.orders.recommended_drivers'))->required()->searchable()
                    ->optionsLimit(PHP_INT_MAX)
                    ->options(app(DriverRecommendationService::class)->recommend($record, PHP_INT_MAX)->mapWithKeys(fn ($row) => [
                        $row['driver']->id => $row['driver']->name.' — '.($row['distance_km'] !== null ? $row['distance_km'].' km' : __('admin.drivers.no_position')),
                    ]))
                    ->helperText(__('admin.orders.recommendation_help')),
                ...$this->restaurantPaymentQuestion($record),
            ])
            ->action(fn (Order $record, array $data) => BusinessAction::run(
                fn ($admin) => $this->service()->assignDriver($record, Driver::findOrFail($data['driver_id']), $admin, $data['restaurant_payment'] ?? null)
            ));
    }

    /** Eligible drivers for a NEW round, fairest first (only free, available, same-city drivers). */
    protected function offerDriverOptions(Order $record): array
    {
        return app(DriverRecommendationService::class)->dispatchCandidates($record, $record->dispatch_round + 1, PHP_INT_MAX)
            ->mapWithKeys(fn ($row) => [$row['driver']->id => implode(' — ', array_filter([
                $row['driver']->name,
                $row['meta']['location_used'] ? __('admin.dispatch.meta_distance', ['km' => $row['meta']['distance_km']]) : __('admin.dispatch.meta_no_fresh_gps'),
                __('admin.dispatch.meta_deliveries_today', ['count' => $row['meta']['deliveries_today']]),
                $row['meta']['last_offered_at'] ? __('admin.dispatch.meta_last_offer', ['ago' => Carbon::parse($row['meta']['last_offered_at'])->diffForHumans()]) : __('admin.dispatch.meta_never_offered'),
            ]))])->all();
    }

    protected function offerDriverField(Order $record): Select
    {
        return Select::make('driver_id')->label(__('admin.dispatch.choose_driver'))->required()->searchable()
            ->optionsLimit(PHP_INT_MAX)
            ->options(fn () => $this->offerDriverOptions($record))
            ->helperText(__('admin.dispatch.choose_driver_help', ['seconds' => DeliveryOfferService::timeoutSeconds()]));
    }

    /** First offer of an order (no dispatch yet): the admin picks the driver; the order stays accepted. */
    protected function sendOfferAction(): Action
    {
        return Action::make('sendOffer')->label(__('admin.dispatch.send_offer'))->icon('heroicon-o-paper-airplane')->color('primary')
            ->visible(fn (Order $record) => ! $record->isPickup() && DeliveryOfferService::enabled() && $record->status === OrderStatus::Accepted
                && $record->dispatch_round === 0 && ! $this->hasPendingOffer($record) && AdminPermissions::currentAllows('orders.assign'))
            ->schema(fn (Order $record) => [$this->adviceComponent($record), $this->offerDriverField($record)])
            ->action(function (Order $record, array $data) {
                BusinessAction::run(fn ($admin) => $this->offers()->offerByAdmin($record, Driver::findOrFail($data['driver_id']), $admin), __('admin.dispatch.offer_sent'));
                $this->afterWorkflowAction();
            });
    }

    /** New admin round (after a no-driver queue, a pause, or to replace the pending offer). */
    protected function restartDispatchAction(): Action
    {
        return Action::make('restartDispatch')->label(__('admin.dispatch.restart'))->icon('heroicon-o-arrow-path')->color('warning')
            ->visible(fn (Order $record) => ! $record->isPickup() && DeliveryOfferService::enabled() && $record->status === OrderStatus::Accepted
                && $record->dispatch_round > 0 && AdminPermissions::currentAllows('orders.assign'))
            ->schema(fn (Order $record) => [$this->adviceComponent($record), $this->offerDriverField($record)])
            ->requiresConfirmation()
            ->modalDescription(fn (Order $record) => $this->hasPendingOffer($record) ? __('admin.dispatch.restart_withdraws') : __('admin.dispatch.restart_help'))
            ->action(function (Order $record, array $data) {
                BusinessAction::run(fn ($admin) => $this->offers()->restartByAdmin($record, Driver::findOrFail($data['driver_id']), $admin), __('admin.dispatch.offer_sent'));
                $this->afterWorkflowAction();
            });
    }

    /** Withdraw = PAUSE: no automatic next driver until an admin sends a new offer. */
    protected function withdrawOfferAction(): Action
    {
        return Action::make('withdrawOffer')->label(__('admin.dispatch.withdraw'))->icon('heroicon-o-hand-raised')->color('gray')
            ->visible(fn (Order $record) => DeliveryOfferService::enabled() && $this->hasPendingOffer($record) && AdminPermissions::currentAllows('orders.assign'))
            ->requiresConfirmation()
            ->modalDescription(__('admin.dispatch.withdraw_help'))
            ->action(function (Order $record) {
                BusinessAction::run(fn ($admin) => $this->offers()->withdrawByAdmin($record, $admin));
                $this->afterWorkflowAction();
            });
    }

    /** Emergency only: assigns without the driver's acceptance; separate permission, reason required, audited. */
    protected function forceAssignAction(): Action
    {
        return Action::make('forceAssign')->label(__('admin.dispatch.force_assign'))->icon('heroicon-o-bolt')->color('danger')
            ->visible(fn (Order $record) => ! $record->isPickup() && DeliveryOfferService::enabled()
                && in_array($record->status, [OrderStatus::Accepted, OrderStatus::Assigned], true) && AdminPermissions::currentAllows('orders.force_assign'))
            ->schema(fn (Order $record) => [
                $this->adviceComponent($record),
                Select::make('driver_id')->label(__('admin.orders.recommended_drivers'))->required()->searchable()
                    ->optionsLimit(PHP_INT_MAX)
                    ->options(app(DriverRecommendationService::class)->recommend($record, PHP_INT_MAX)->mapWithKeys(fn ($row) => [
                        $row['driver']->id => $row['driver']->name.' — '.($row['distance_km'] !== null ? $row['distance_km'].' km' : __('admin.drivers.no_position')),
                    ])),
                Textarea::make('reason')->label(__('admin.dispatch.force_reason'))->required()->minLength(5)->maxLength(500),
                ...$this->restaurantPaymentQuestion($record),
            ])
            ->requiresConfirmation()
            ->modalIcon('heroicon-o-exclamation-triangle')
            ->modalDescription(__('admin.dispatch.force_warning'))
            ->action(function (Order $record, array $data) {
                BusinessAction::run(fn ($admin) => $this->service()->forceAssignDriver($record, Driver::findOrFail($data['driver_id']), $admin, (string) $data['reason'], $data['restaurant_payment'] ?? null));
                $this->afterWorkflowAction();
            });
    }

    protected function cancelAction(): Action
    {
        $afterPickup = fn (Order $record) => $record->status->isAfterPickup();
        $walletPayment = fn (Order $record) => $record->payments()->whereHas('method', fn ($query) => $query->where('kind', 'wallet'))->first();
        $cashPayment = fn (Order $record) => $record->payments()->whereHas('method', fn ($query) => $query->where('kind', 'cash'))->first();

        return Action::make('cancel')->label(__('admin.orders.cancel'))->icon('heroicon-o-x-circle')->color('danger')
            ->visible(fn (Order $record) => in_array($record->status, [OrderStatus::Pending, OrderStatus::Accepted, ...OrderStatus::onTheRoadCases()], true)
                && AdminPermissions::currentAllows('orders.cancel')
                && (! $afterPickup($record) || AdminPermissions::currentAllows('orders.cancel_after_pickup')))
            ->schema(fn (Order $record) => array_filter([
                Hidden::make('idempotency_key')->default(fn () => (string) Str::uuid()),
                Select::make('reason_code')->label(__('admin.fields.reason'))->required()
                    ->options(collect(OrderCancellation::REASONS)->mapWithKeys(fn ($r) => [$r => __("admin.orders.reason_{$r}")])),
                Textarea::make('note')->label(__('admin.fields.note'))->maxLength(500)->required($afterPickup($record)),
                $afterPickup($record) ? Section::make(__('admin.orders.after_pickup'))->description(__('admin.orders.after_pickup_help'))->schema([
                    Select::make('driver_handling')->label(__('admin.fields.driver_handling'))->required()
                        ->options(collect(OrderCancellation::DRIVER_HANDLING)->reject(fn ($h) => $h === 'not_applicable')
                            ->mapWithKeys(fn ($h) => [$h => __("admin.orders.handling_{$h}")])),
                    // Typed in the order currency's displayed denomination (new SYP);
                    // Fields::recordMoney hands stored units (old SYP) to the service.
                    Fields::recordMoney('cash_collected_amount', $record->currency)->minValue(0)
                        ->maxValue(fn () => (float) Fields::presentedDefault($cashPayment($record)?->amount, $record->currency))->default(0)
                        ->visible(fn () => $cashPayment($record) !== null),
                    Fields::recordMoney('wallet_reversal_amount', $record->currency)->minValue(0)
                        ->maxValue(fn () => (float) Fields::presentedDefault((string) ($walletPayment($record)?->returnableAmount() ?? 0), $record->currency))
                        ->default(fn () => Fields::presentedDefault((string) ($walletPayment($record)?->returnableAmount() ?? 0), $record->currency))
                        ->visible(fn () => $walletPayment($record) !== null),
                    Fields::recordMoney('refund_collected_cash_amount', $record->currency)->minValue(0)->default(0)
                        ->lte('cash_collected_amount')
                        ->helperText(__('admin.orders.refund_cash_help'))
                        ->visible(fn () => $cashPayment($record) !== null && AdminPermissions::currentAllows('refunds.create')),
                    Toggle::make('restore_free_delivery')->label(__('admin.fields.restore_free_delivery'))
                        ->visible(fn () => $record->free_delivery_applied),
                ]) : null,
            ]))
            ->requiresConfirmation()
            ->modalDescription(fn (Order $record) => $afterPickup($record) ? __('admin.orders.cancel_after_pickup_warning') : __('admin.orders.cancel_warning'))
            ->action(fn (Order $record, array $data) => BusinessAction::run(fn ($admin) => $this->service()->cancelByAdmin($record, $admin, $data)));
    }
}
