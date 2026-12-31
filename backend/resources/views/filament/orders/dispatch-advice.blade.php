{{-- WAFFRLI (2026-12-26, phase 6) — road travel advice for one order
     (DispatchAdvisor). Advice only: nothing is assigned from here. --}}
@php($t = fn (?string $iso) => $iso ? \App\Support\Time\AdminTimezone::local(\Illuminate\Support\Carbon::parse($iso))->format('H:i') : null)
<div class="wf-ful" data-testid="dispatch-advice">
    <div class="wf-ful__head">
        <span>{{ __('fulfilment.admin.ready_expected', ['at' => $t($advice['expected_ready_at'])]) }}</span>
        @if ($advice['recommended_dispatch_at'])
            <x-filament::badge color="success" icon="heroicon-m-clock">{{ __('fulfilment.admin.send_at', ['at' => $t($advice['recommended_dispatch_at'])]) }}</x-filament::badge>
        @endif
    </div>
    @if ($advice['available'])
        <p class="wf-ful__muted">{{ __('fulfilment.admin.advice_how', ['buffer' => $advice['buffer_minutes']]) }}</p>
    @else
        <div class="wf-ful__alert" data-severity="warning">
            <x-filament::icon icon="heroicon-m-exclamation-triangle" class="wf-ful__alert-icon" />
            <span>{{ __('fulfilment.advice_reasons.'.$advice['reason']).__('messages.sentence_separator').__('fulfilment.admin.fixed_rule', ['at' => $t($advice['fixed_alert_at'])]) }}</span>
        </div>
    @endif
    @if ($advice['candidates'] !== [])
        <div class="wf-ful__scroll">
            <table class="wf-ful__table">
                <thead><tr>
                    <th>{{ __('admin.table.driver') }}</th><th>{{ __('fulfilment.admin.road_time') }}</th><th>{{ __('fulfilment.admin.arrival') }}</th>
                    <th>{{ __('fulfilment.admin.expected_wait') }}</th><th>{{ __('fulfilment.admin.open_orders') }}</th><th>{{ __('fulfilment.admin.position') }}</th>
                </tr></thead>
                <tbody>
                    @foreach ($advice['candidates'] as $c)
                        <tr data-best="{{ $c['driver_id'] === $advice['best_driver_id'] ? 'yes' : 'no' }}">
                            <td><strong>{{ $c['name'] }}</strong>@if ($c['driver_id'] === $advice['best_driver_id']) <x-filament::badge color="success" size="sm" class="wf-inline">{{ __('fulfilment.admin.best') }}</x-filament::badge>@endif</td>
                            <td>{{ $c['travel_minutes'] !== null ? __('fulfilment.admin.about_minutes', ['count' => $c['travel_minutes']]) : __('fulfilment.admin.unknown') }}</td>
                            <td>{{ $c['arrival_at'] ? __($c['estimate_is_minimum'] ? 'fulfilment.admin.earliest' : 'fulfilment.admin.if_now', ['at' => $t($c['arrival_at'])]) : '—' }}</td>
                            <td>@if ($c['late_minutes']) {{ __('fulfilment.admin.late_by', ['count' => $c['late_minutes']]) }} @elseif ($c['waiting_minutes'] !== null) {{ __('fulfilment.admin.waits', ['count' => $c['waiting_minutes']]) }} @else — @endif</td>
                            <td class="wf-num">{{ $c['active_orders'] }}</td>
                            <td>@if ($c['location_at']) {{ \Illuminate\Support\Carbon::parse($c['location_at'])->locale(app()->getLocale())->diffForHumans() }}@unless ($c['location_fresh']) · {{ __('fulfilment.admin.stale') }}@endunless @else {{ __('admin.drivers.no_position') }} @endif</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
