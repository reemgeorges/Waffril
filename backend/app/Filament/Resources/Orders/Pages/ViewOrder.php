<?php

namespace App\Filament\Resources\Orders\Pages;

use App\Enums\OrderStatus;
use App\Filament\Resources\Orders\Concerns\OrderWorkflowActions;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Support\BusinessAction;
use App\Filament\Support\Fields;
use App\Models\Driver;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Services\Driver\DriverDeliveryService;
use App\Services\Driver\DriverMovementReport;
use App\Services\Order\RefundService;
use App\Support\Auth\AdminPermissions;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Attributes\On;

/**
 * WAFFRLI (2026-10-31). Order workflow actions. Every action calls the
 * shared services, which enforce permissions, transitions and financial
 * caps; the visibility rules here only hide actions that cannot apply.
 */
class ViewOrder extends ViewRecord
{
    use OrderWorkflowActions;

    protected static string $resource = OrderResource::class;

    /** UX redesign round 2: "Order DEMO-0028" instead of a generic "View order". */
    public function getTitle(): string
    {
        return __('admin.orders.title_number', ['number' => $this->getRecord()->order_number]);
    }

    public function getSubheading(): ?string
    {
        $record = $this->getRecord();

        return collect([$record->statusLabel(), $record->isPickup() ? __('fulfilment.fulfillment_methods.pickup') : null, $record->branch?->store?->name, $record->branch?->name])->filter()->implode(' · ');
    }

    /** Dispatch B4: the dispatch panel polls this; realtime admin.orders events call it too. */
    public function refreshDispatch(): void
    {
        $this->record->refresh();
    }

    protected function afterWorkflowAction(mixed $result = null): mixed
    {
        $this->refreshDispatch();

        return $result;
    }

    #[On('waffrli-orders-changed')]
    public function refreshFromRealtime(): void
    {
        $this->refreshDispatch();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('driverMovement')->label(__('driver_movement.order_title'))->icon('heroicon-o-map')->color('gray')
                ->visible(fn (Order $record) => ! $record->isPickup() && AdminPermissions::currentAllows('orders.view'))
                ->modalHeading(__('driver_movement.order_title'))->modalWidth('4xl')->modalSubmitAction(false)
                ->modalContent(function (Order $record) {
                    abort_unless(AdminPermissions::currentAllows('orders.view'), 403);
                    $report = app(DriverMovementReport::class)->order((int) $record->id);

                    return view('filament.driver-movement.order', compact('record', 'report'));
                }),
            $this->acceptAction(),
            $this->confirmOnBehalfAction(),
            $this->resolveIssueAction(),
            $this->markReadyAction(),
            $this->handOverAction(),
            $this->assignAction(),
            $this->sendOfferAction(),
            $this->restartDispatchAction(),
            $this->withdrawOfferAction(),
            $this->forceAssignAction(),
            $this->unassignAction(),
            $this->clearRestaurantPaymentCheckAction(),
            // WAFFRLI driver API (2026-11-02): proof-of-delivery photo from the private disk.
            Action::make('deliveryPhoto')->label(__('admin.orders.delivery_photo'))->icon('heroicon-o-camera')->color('gray')
                ->visible(fn (Order $record) => filled($record->delivery_photo_path) && AdminPermissions::currentAllows('orders.view'))
                ->action(fn (Order $record) => Storage::disk(DriverDeliveryService::PHOTO_DISK)->download($record->delivery_photo_path)),
            ActionGroup::make([
                $this->changeEstimateAction(), $this->adviceAction(), $this->authorizePickupAction(), $this->takeOverAction(),
                $this->recordRestaurantPaymentAction(), $this->cancelAction(), $this->refundAction(),
            ])->label(__('admin.orders.more'))->button(),
        ];
    }

    protected function refundAction(): Action
    {
        return Action::make('refund')->label(__('admin.orders.refund'))->icon('heroicon-o-arrow-uturn-left')->color('warning')
            ->visible(fn (Order $record) => $record->status === OrderStatus::Delivered && AdminPermissions::currentAllows('refunds.create'))
            ->schema(fn (Order $record) => [
                Hidden::make('idempotency_key')->default(fn () => (string) Str::uuid()),
                Select::make('order_payment_id')->label(__('admin.fields.payment'))->required()
                    ->options($record->payments()->with('method')->get()
                        ->filter(fn (OrderPayment $p) => $p->returnableAmount()->isGreaterThan(0))
                        ->mapWithKeys(fn (OrderPayment $p) => [$p->id => $p->method?->name.' — '.__('admin.orders.refundable_up_to', ['amount' => Fields::formatMoney((string) $p->returnableAmount(), $record->currency)])])),
                Fields::recordMoney('amount', $record->currency)->required()->gt(0),
                TextInput::make('reason_code')->label(__('admin.fields.reason'))->required()->maxLength(32)->alphaDash(),
                Textarea::make('note')->label(__('admin.fields.note'))->maxLength(500),
            ])
            ->modalDescription(__('admin.orders.refund_help'))
            ->requiresConfirmation()
            ->action(fn (Order $record, array $data) => BusinessAction::run(fn ($admin) => app(RefundService::class)->refund(
                OrderPayment::where('order_id', $record->id)->findOrFail($data['order_payment_id']),
                (string) $data['amount'], $data['reason_code'], $data['note'] ?? null, $admin, $data['idempotency_key'],
            )));
    }
}
