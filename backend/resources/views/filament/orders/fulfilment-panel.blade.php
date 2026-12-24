{{-- WAFFRLI (2026-12-26, phase 6) — store confirmation and preparation of one
     order. Clocks run from server times (operations/countdown). --}}
@php
    use App\Enums\FulfilmentState;
    use App\Services\Fulfilment\OperationsBoard;
    $f = $panel['f'];
    $order = $panel['order'];
@endphp
<div class="wf-ful" data-testid="fulfilment-panel">
    <div class="wf-ful__head">
        <x-filament::badge :color="$f->state->color()" data-testid="fulfilment-state">{{ $f->state->label() }}</x-filament::badge>
        <x-filament::badge color="gray">{{ __('fulfilment.modes.'.$f->processing_mode) }}</x-filament::badge>
        @if ($f->state === FulfilmentState::AwaitingStore && $f->isStoreManaged())
            <span>{{ __('fulfilment.admin.confirm_until', ['at' => \App\Support\Time\AdminTimezone::local($f->confirmation_deadline_at)->format('H:i:s')]) }}</span>
            @include('filament.operations.countdown', ['at' => $f->confirmation_deadline_at, 'id' => 'panel-c'])
        @elseif ($f->state === FulfilmentState::Preparing)
            <span>{{ __('fulfilment.admin.ready_expected', ['at' => \App\Support\Time\AdminTimezone::local($f->current_ready_at)->format('H:i')]) }}</span>
            @include('filament.operations.countdown', ['at' => $f->current_ready_at, 'id' => 'panel-p'])
        @elseif ($f->state === FulfilmentState::Ready)
            <span>{{ __('fulfilment.admin.ready_since', ['at' => \App\Support\Time\AdminTimezone::local($f->ready_at)->format('H:i')]) }}</span>
            @include('filament.operations.countdown', ['at' => $f->ready_at, 'up' => true, 'id' => 'panel-r'])
        @endif
        @if ($f->state->isOpen())
            <span class="wf-ful__muted">{{ __('fulfilment.admin.next_by', ['who' => __('fulfilment.actors.'.OperationsBoard::responsible($order))]) }}</span>
        @endif
    </div>

    @if (! $f->isAppMode() && $f->mode_reason)
        <p class="wf-ful__muted">{{ __('fulfilment.admin.manual_because', ['reason' => __('fulfilment.mode_reasons.'.$f->mode_reason)]) }}</p>
    @elseif ($f->taken_over_at)
        <p class="wf-ful__muted">{{ __('fulfilment.admin.taken_over_note') }}</p>
    @endif

    @foreach ($panel['alerts'] as $alert)
        <div class="wf-ful__alert" data-severity="{{ $alert->severity }}" data-testid="alert-{{ $alert->type }}">
            <x-filament::icon icon="heroicon-m-exclamation-triangle" class="wf-ful__alert-icon" />
            <span><strong>{{ __('fulfilment.alerts.'.$alert->type) }}</strong> — {{ __('fulfilment.alert_help.'.$alert->type) }}
                <span class="wf-ful__muted">({{ \App\Support\Time\AdminTimezone::local($alert->opened_at)->format('H:i') }})</span></span>
        </div>
    @endforeach

    @if ($panel['issue'])
        @include('filament.orders.issue', ['issue' => $panel['issue'], 'order' => $order])
    @endif

    <dl class="wf-ful__facts">
        @foreach ($panel['facts'] as $key => $value)
            <div><dt>{{ __('fulfilment.facts.'.$key) }}</dt><dd class="wf-num" dir="ltr">{{ $value }}</dd></div>
        @endforeach
        @if ($panel['method'])
            <div><dt>{{ __('fulfilment.facts.method') }}</dt><dd>{{ $panel['method'] }}</dd></div>
        @endif
    </dl>
    @if ($panel['without_ready'])
        <p class="wf-ful__muted">{{ __('fulfilment.admin.collected_without_ready') }}</p>
    @endif

    <details class="wf-ful__timeline">
        <summary>{{ __('fulfilment.admin.timeline') }}</summary>
        <ol>
            @foreach ($timeline as $event)
                <li><span class="wf-num" dir="ltr">{{ $event['at'] }}</span> <strong>{{ $event['label'] }}</strong>
                    <span class="wf-ful__muted">{{ $event['actor'] }}@if ($event['detail']) · {{ $event['detail'] }}@endif</span></li>
            @endforeach
        </ol>
    </details>
</div>
