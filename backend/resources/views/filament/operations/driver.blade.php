@php
    use App\Enums\OrderStatus;
    use App\Support\Time\AdminTimezone;
    $order = $getRecord();
    $f = $order->fulfilment;
    $offer = $order->pendingDeliveryOffer;
    $eta = ($f?->dispatch_estimate['kind'] ?? null) === 'arrival' && (int) ($f->dispatch_estimate['driver_id'] ?? 0) === (int) $order->driver_id ? $f->dispatch_estimate : null;
@endphp
<div class="wf-ops-cell">
    @if ($order->isPickup())
        <strong class="wf-ops-cell__name">{{ __('fulfilment.fulfillment_methods.pickup') }}</strong>
        <span class="wf-ops-cell__muted">{{ __('admin.pickup.no_driver') }}</span>
    @elseif ($order->driver)
        <strong class="wf-ops-cell__name">{{ $order->driver->name }}</strong>
        @if ($order->status === OrderStatus::Assigned)
            @if ($f?->store_arrived_at)
                <span class="wf-ops-cell__muted">{{ __('fulfilment.admin.at_store_since', ['at' => AdminTimezone::local($f->store_arrived_at)->format('H:i')]) }}</span>
                @include('filament.operations.countdown', ['at' => $f->store_arrived_at, 'up' => true, 'id' => 'd'.$order->id])
            @elseif ($eta && $eta['available'])
                <span class="wf-ops-cell__muted">{{ __($eta['is_minimum'] ? 'fulfilment.admin.arrives_earliest' : 'fulfilment.admin.arrives_about', ['at' => AdminTimezone::local(\Illuminate\Support\Carbon::parse($eta['arrival_at']))->format('H:i')]) }}</span>
            @elseif ($f)
                <span class="wf-ops-cell__muted">{{ __('fulfilment.pickup.'.($f->store_en_route_at ? 'en_route' : 'assigned')) }} · {{ __('fulfilment.admin.no_arrival_estimate') }}</span>
            @endif
        @else
            <span class="wf-ops-cell__muted">{{ $order->status->label() }}</span>
        @endif
    @elseif ($offer)
        <strong class="wf-ops-cell__name">{{ $offer->driver?->name }}</strong>
        <span class="wf-ops-cell__muted">{{ __('fulfilment.admin.offer_pending') }}</span>
        @include('filament.operations.countdown', ['at' => $offer->expires_at, 'id' => 'o'.$offer->id])
    @else
        <span class="wf-ops-cell__muted">{{ $order->status === OrderStatus::Accepted ? __('admin.table.not_assigned') : '—' }}</span>
    @endif
</div>
