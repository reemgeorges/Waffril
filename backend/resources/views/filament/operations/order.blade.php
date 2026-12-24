@php($order = $getRecord())
<div class="wf-ops-cell">
    <a class="wf-ops-cell__name wf-link" href="{{ \App\Filament\Resources\Orders\OrderResource::getUrl('view', ['record' => $order]) }}"><bdi>{{ $order->order_number }}</bdi></a>
    <span>{{ $order->branch?->store?->name }} · {{ $order->branch?->name }}</span>
    <span class="wf-ops-cell__muted">{{ $order->status->label() }} · {{ $order->created_at?->diffForHumans() }}</span>
</div>
