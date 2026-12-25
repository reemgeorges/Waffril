<?php

namespace App\Notifications;

use App\Models\Order;
use App\Models\OrderFulfilment;
use Illuminate\Support\Carbon;
use Ramsey\Uuid\Uuid;

/**
 * WAFFRLI (2026-12-26, phase 6) — preparation news for the assigned driver
 * (time changed, ready, overdue). The push is dropped when the order is no
 * longer assigned to this driver or has moved on.
 */
class DriverPreparationUpdate extends AppNotification
{
    public const KINDS = ['estimate_changed' => ['preparing'], 'ready' => ['ready'], 'preparation_overdue' => ['preparing'], 'pickup_authorized' => ['preparing', 'ready']];

    /** Shown without a sound (Android channel `driver_order_updates`). */
    private const QUIET = ['estimate_changed', 'preparation_overdue'];

    public string $eventId;

    public function __construct(public string $kind, public Order $order, public OrderFulfilment $fulfilment, public int $driverId)
    {
        $key = 'waffrli:driver-preparation:'.$order->id.':'.$kind.':v'.$fulfilment->revision;
        $this->eventId = Uuid::uuid5(Uuid::NAMESPACE_URL, $key)->toString();
        $this->id = Uuid::uuid5(Uuid::NAMESPACE_URL, $key.':driver:'.$driverId)->toString();
    }

    public function event(): string
    {
        return 'driver.order_'.($this->kind === 'ready' ? 'ready_for_pickup' : $this->kind);
    }

    protected function texts(): array
    {
        // Minutes, not a clock time: the phone's own timezone may differ; the app shows the exact time.
        $replace = [
            'number' => $this->order->order_number,
            'minutes' => max(0, (int) ceil(Carbon::now()->diffInSeconds($this->fulfilment->current_ready_at, false) / 60)),
        ];

        return [
            'title' => $this->both('fulfilment.notifications.driver.'.$this->kind.'.title', $replace),
            'body' => $this->both('fulfilment.notifications.driver.'.$this->kind.'.body', $replace),
        ];
    }

    protected function references(): array
    {
        return [
            'event_id' => $this->eventId,
            'order_id' => (int) $this->order->id,
            'order_number' => (string) $this->order->order_number,
            'preparation_state' => $this->fulfilment->state->value,
            'revision' => (int) $this->fulfilment->revision,
            'expected_ready_at' => $this->fulfilment->driverReadyAt()?->toIso8601String(),
        ];
    }

    public function toPush(object $notifiable): array
    {
        return parent::toPush($notifiable) + [
            'expires_at' => Carbon::now()->addMinutes(30)->toIso8601String(),
            'relevant_while' => ['order_id' => (int) $this->order->id, 'states' => self::KINDS[$this->kind], 'driver_id' => $this->driverId],
            'tag' => DriverOrderUpdate::tag((int) $this->order->id),
        ] + (in_array($this->kind, self::QUIET, true) ? ['channel' => 'driver_order_updates'] : []);
    }
}
