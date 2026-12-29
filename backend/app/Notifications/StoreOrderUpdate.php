<?php

namespace App\Notifications;

use App\Models\Order;
use App\Models\OrderFulfilment;
use App\Models\StoreAccount;
use App\Notifications\Channels\PushChannel;
use Illuminate\Support\Carbon;
use Ramsey\Uuid\Uuid;

/**
 * WAFFRLI (2026-12-26, phase 6) — an order event for one store account:
 * stored, live on store-account.{id}, and FCM.
 *
 * - The notification id is derived from (account, order, kind, occurrence):
 *   the same event is stored and pushed once per account and device, however
 *   often it is dispatched. `event_id` is shared by all accounts.
 * - Order alerts are pushed even while one of the account's devices is
 *   connected: the same account may be signed in on a tablet in the kitchen
 *   and a phone in a pocket. The app drops duplicates by `event_id`.
 * - `relevant_while`: the push job re-reads the order and drops a message
 *   that no longer applies (e.g. a reminder for an order already confirmed).
 */
class StoreOrderUpdate extends AppNotification
{
    /** kind => states in which the message is still worth pushing (null = always). */
    public const KINDS = [
        'new_order' => ['awaiting_store'],
        'confirmation_reminder' => ['awaiting_store'],
        'confirmation_deadline_exceeded' => ['awaiting_store'],
        'admin_confirmed' => null,
        'taken_over' => null,
        'cancelled' => null,
        'estimate_changed' => ['preparing'],
        'driver_assigned' => ['preparing', 'ready'],
        'driver_reassigned' => ['preparing', 'ready'],
        'driver_unassigned' => ['preparing', 'ready'],
        'driver_arrived' => ['preparing', 'ready'],
        'preparation_overdue' => ['preparing'],
        'ready_by_admin' => ['ready'],
        'collected' => null,
        'issue_resolved' => null,
        // 2027-01-02: the customer collected a self-pickup order.
        'collected_by_customer' => null,
    ];

    /** An employee may switch off push and sound for these; every other kind is an essential alert. */
    public const OPTIONAL = ['driver_assigned', 'driver_reassigned', 'driver_unassigned', 'collected', 'collected_by_customer', 'ready_by_admin'];

    /** The employee has to act now: the loud channel of the app. The first three play the order sound. */
    private const URGENT = ['new_order', 'confirmation_reminder', 'confirmation_deadline_exceeded', 'cancelled', 'driver_arrived', 'preparation_overdue'];

    /** A push older than this helps nobody. */
    private const TTL_MINUTES = 30;

    public string $eventId;

    public function __construct(public string $kind, public Order $order, public OrderFulfilment $fulfilment, public string $occurrence, int $accountId)
    {
        $key = 'waffrli:store-order:'.$order->id.':'.$kind.':'.$occurrence;
        $this->eventId = Uuid::uuid5(Uuid::NAMESPACE_URL, $key)->toString();
        $this->id = Uuid::uuid5(Uuid::NAMESPACE_URL, $key.':account:'.$accountId)->toString();
    }

    public function via(object $notifiable): array
    {
        $muted = $notifiable instanceof StoreAccount && in_array($this->kind, self::OPTIONAL, true)
            && in_array($this->kind, (array) ($notifiable->notification_preferences['muted'] ?? []), true);

        return $muted ? ['database', 'broadcast'] : ['database', 'broadcast', PushChannel::class];
    }

    public function event(): string
    {
        return 'store.'.$this->kind;
    }

    protected function texts(): array
    {
        $replace = ['number' => $this->order->order_number, 'minutes' => $this->fulfilment->threshold('confirmation_deadline_minutes')];

        return [
            'title' => $this->both('fulfilment.notifications.store.'.$this->kind.'.title', $replace),
            'body' => $this->both('fulfilment.notifications.store.'.$this->kind.'.body', $replace),
        ];
    }

    protected function references(): array
    {
        return [
            'event_id' => $this->eventId,
            'order_id' => (int) $this->order->id,
            'order_number' => (string) $this->order->order_number,
            'fulfillment_method' => (string) $this->order->fulfillment_method,
            'branch_id' => (int) $this->fulfilment->branch_id,
            'state' => $this->fulfilment->state->value,
            'revision' => (int) $this->fulfilment->revision,
            'confirmation_deadline_at' => $this->fulfilment->state->value === 'awaiting_store' ? $this->fulfilment->confirmation_deadline_at?->toIso8601String() : null,
            'expected_ready_at' => $this->fulfilment->current_ready_at?->toIso8601String(),
        ];
    }

    public function toPush(object $notifiable): array
    {
        return parent::toPush($notifiable) + [
            'expires_at' => Carbon::now()->addMinutes(self::TTL_MINUTES)->toIso8601String(),
            'relevant_while' => ['order_id' => (int) $this->order->id, 'states' => self::KINDS[$this->kind] ?? null],
            'even_when_online' => true,
            'alert' => [
                'channel' => in_array($this->kind, self::URGENT, true) ? 'store_orders_urgent' : 'store_updates',
                'sound' => in_array($this->kind, array_slice(self::URGENT, 0, 3), true) ? 'store_new_order' : 'default',
            ],
        ];
    }
}
