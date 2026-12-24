@php
    use App\Enums\FulfilmentState;
    use App\Enums\OrderStatus;
    use App\Models\OperationalAlert;
    use App\Services\Fulfilment\OperationsBoard;
    $order = $getRecord();
    $f = $order->fulfilment;
@endphp
<div class="wf-ops-cell">
    <x-filament::badge :color="$f?->state->color() ?? 'gray'">
        {{ $f?->state->label() ?? __('fulfilment.admin.'.($order->status === OrderStatus::Pending ? 'review' : 'untracked')) }}
    </x-filament::badge>
    <span class="wf-ops-cell__muted">@if ($f){{ __('fulfilment.modes.'.$f->processing_mode) }} · @endif{{ __('fulfilment.admin.next_by', ['who' => __('fulfilment.actors.'.OperationsBoard::responsible($order))]) }}</span>
    @foreach ($order->operationalAlerts->whereNull('resolved_at')->sortBy(fn ($alert) => $alert->severity !== OperationalAlert::URGENT) as $alert)
        <span class="wf-ops-cell__alert" data-severity="{{ $alert->severity }}">
            <x-filament::icon icon="heroicon-m-exclamation-triangle" aria-hidden="true" />{{ __('fulfilment.alerts.'.$alert->type) }}
        </span>
    @endforeach
</div>
