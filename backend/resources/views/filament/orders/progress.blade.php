{{-- Order progress stepper (UX redesign round 2, 2026-11-11): where the order
     stands, each completed step with its time. A cancelled order shows the
     steps it reached and then "Cancelled". Display only. --}}
@php
    use App\Enums\OrderStatus;
    $status = $record->status;
    $times = [
        'pending' => $record->created_at,
        'accepted' => $record->accepted_at,
        'assigned' => $record->assigned_at,
        'picked_up' => $record->picked_up_at,
        'driver_arrived' => $record->driver_arrived_at,
        'delivered' => $record->delivered_at,
    ];
    if ($record->isPickup()) {
        // Self-pickup: the restaurant's steps; nobody drives.
        $times = ['submitted' => $record->created_at, 'confirmed' => $record->accepted_at, 'preparing' => $record->fulfilment?->preparation_started_at,
            'ready_for_pickup' => $record->fulfilment?->ready_at, 'collected' => $record->pickup?->collected_at];
    }
    $order = array_keys($times);
    $cancelled = $status === OrderStatus::Cancelled;
    $reached = $cancelled
        ? count(array_filter($times))
        : array_search($record->isPickup() ? \App\Services\Order\PickupService::stage($record) : $status->value, $order, true) + 1;
    $fmt = fn ($at) => \App\Support\Time\AdminTimezone::format($at, \App\Filament\Support\TableDefaults::dateTimeFormat());   // the admin's own zone (2026-11-17)
@endphp
<ol class="wf-steps" data-cancelled="{{ $cancelled ? 'yes' : 'no' }}" aria-label="{{ __('admin.orders.progress') }}">
    @foreach ($order as $i => $step)
        @php($done = $i < $reached)
        @php($current = ! $cancelled && $i === $reached - 1 && $status !== OrderStatus::Delivered)
        <li class="wf-step" data-state="{{ $current ? 'current' : ($done ? 'done' : 'todo') }}" @if ($current) aria-current="step" @endif>
            <span class="wf-step__dot" aria-hidden="true">
                @if ($done && ! $current)
                    <x-filament::icon icon="heroicon-m-check" class="wf-step__icon" />
                @else
                    {{ $i + 1 }}
                @endif
            </span>
            <span class="wf-step__text">
                <span class="wf-step__label">{{ $record->isPickup() ? __('fulfilment.customer_pickup.stages.'.$step) : OrderStatus::from($step)->label() }}</span>
                <span class="wf-step__time">{{ $done ? ($fmt($times[$step]) ?? '—') : '' }}</span>
            </span>
        </li>
    @endforeach
    @if ($cancelled)
        <li class="wf-step" data-state="cancelled">
            <span class="wf-step__dot" aria-hidden="true"><x-filament::icon icon="heroicon-m-x-mark" class="wf-step__icon" /></span>
            <span class="wf-step__text">
                <span class="wf-step__label">{{ OrderStatus::Cancelled->label() }}</span>
                <span class="wf-step__time">{{ $fmt($record->cancellation?->created_at ?? $record->updated_at) }}</span>
            </span>
        </li>
    @endif
</ol>
