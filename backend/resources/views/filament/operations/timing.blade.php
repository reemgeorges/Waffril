@php
    use App\Enums\FulfilmentState;
    use App\Support\Time\AdminTimezone;
    $order = $getRecord();
    $f = $order->fulfilment;
    $time = fn ($at) => AdminTimezone::local($at)?->format('H:i');
@endphp
<div class="wf-ops-cell">
    @if ($f === null)
        <span class="wf-ops-cell__muted">{{ $order->status === \App\Enums\OrderStatus::Pending ? __('fulfilment.admin.waiting_since') : '—' }}</span>
        @if ($order->status === \App\Enums\OrderStatus::Pending)
            @include('filament.operations.countdown', ['at' => $order->created_at, 'up' => true, 'id' => 'w'.$order->id])
        @endif
    @elseif ($f->state === FulfilmentState::AwaitingStore && $f->taken_over_at === null)
        <span class="wf-ops-cell__muted">{{ __('fulfilment.admin.confirm_until', ['at' => AdminTimezone::local($f->confirmation_deadline_at)->format('H:i:s')]) }}</span>
        @include('filament.operations.countdown', ['at' => $f->confirmation_deadline_at, 'id' => 'c'.$order->id])
    @elseif ($f->state === FulfilmentState::Preparing)
        <span class="wf-ops-cell__muted">{{ __('fulfilment.admin.ready_expected', ['at' => $time($f->current_ready_at)]) }}@if ($f->estimate_changes > 0) · {{ __('fulfilment.admin.first_estimate', ['at' => $time($f->original_ready_at)]) }}@endif</span>
        @include('filament.operations.countdown', ['at' => $f->current_ready_at, 'id' => 'p'.$order->id])
    @elseif ($f->state === FulfilmentState::Ready)
        <span class="wf-ops-cell__muted">{{ __('fulfilment.admin.ready_since', ['at' => $time($f->ready_at)]) }}</span>
        @include('filament.operations.countdown', ['at' => $f->ready_at, 'up' => true, 'id' => 'r'.$order->id])
    @elseif ($f->state === FulfilmentState::Collected)
        <span class="wf-ops-cell__muted">{{ __('fulfilment.admin.collected_at', ['at' => $time($f->collected_at)]) }}</span>
    @else
        <span class="wf-ops-cell__muted">{{ __('fulfilment.admin.needs_decision') }}</span>
    @endif
</div>
