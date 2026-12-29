{{-- WAFFRLI (2026-12-26, phase 6) — preparation reports: three groups of
     delays (administrators, stores, drivers), rates, reasons and one line per
     store, branch or driver. Every average says how many orders it covers. --}}
@php
    use App\Filament\Pages\FulfilmentReportPage as Page;
    use App\Services\Fulfilment\FulfilmentReport as Report;
    $s = $this->summary;
@endphp
<x-filament-panels::page>
    {{ $this->form }}

    <p class="wf-rep__lead" data-testid="report-totals">
        {{ __('fulfilment.report.totals', ['orders' => $s['orders'], 'pickup' => $s['pickup_orders'], 'collected' => $s['collected'], 'cancelled' => $s['cancelled']]) }}
    </p>

    @if ($s['orders'] === 0)
        <x-filament::section><p class="wf-ful__muted">{{ __('fulfilment.report.empty') }}</p></x-filament::section>
    @endif

    <div class="wf-rep">
        @foreach (['store', 'admin', 'driver', 'all'] as $owner)
            <x-filament::section :heading="__('fulfilment.report.owners.'.$owner)" :description="__('fulfilment.report.owner_help.'.$owner)" data-testid="report-{{ $owner }}">
                <div class="wf-ful__scroll">
                    <table class="wf-ful__table">
                        <thead><tr>
                            <th scope="col">{{ __('fulfilment.report.metric') }}</th>
                            <th scope="col">{{ __('fulfilment.report.average') }}</th>
                            <th scope="col">{{ __('fulfilment.report.orders') }}</th>
                        </tr></thead>
                        <tbody>
                            @foreach (array_keys(Report::DURATIONS, $owner, true) as $key)
                                <tr>
                                    <td><strong>{{ __("fulfilment.report.metrics.$key.label") }}</strong><br><span class="wf-ful__muted">{{ __("fulfilment.report.metrics.$key.help") }}</span></td>
                                    <td class="wf-num">
                                        <bdi>{{ Page::duration($s['durations'][$key]['seconds']) }}</bdi>
                                        @if ($key === 'response')
                                            <br><span class="wf-ful__muted">{{ __('fulfilment.report.median') }} <bdi>{{ Page::duration($s['median_response']) }}</bdi></span>
                                        @endif
                                    </td>
                                    <td class="wf-num">{{ $s['durations'][$key]['orders'] }}</td>
                                </tr>
                            @endforeach
                            @if ($owner === 'store')
                                <tr>
                                    <td><strong>{{ __('fulfilment.report.metrics.extensions.label') }}</strong><br><span class="wf-ful__muted">{{ __('fulfilment.report.metrics.extensions.help') }}</span></td>
                                    <td class="wf-num">{{ $s['extensions'] ?? '—' }}</td>
                                    <td class="wf-num">{{ $s['rates']['extended']['of'] }}</td>
                                </tr>
                            @endif
                        </tbody>
                    </table>
                </div>
            </x-filament::section>
        @endforeach

        <x-filament::section :heading="__('fulfilment.report.rates')" data-testid="report-rates">
            <div class="wf-ful__scroll">
                <table class="wf-ful__table">
                    <tbody>
                        @foreach (Report::RATES as $key)
                            <tr>
                                <td><strong>{{ __("fulfilment.report.metrics.$key.label") }}</strong><br><span class="wf-ful__muted">{{ __("fulfilment.report.metrics.$key.help") }}</span></td>
                                <td class="wf-num"><bdi>{{ Page::rate($s['rates'][$key]['count'], $s['rates'][$key]['of']) }}</bdi></td>
                                <td class="wf-num"><bdi>{{ $s['rates'][$key]['count'] }} / {{ $s['rates'][$key]['of'] }}</bdi></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-filament::section>

        <x-filament::section :heading="__('fulfilment.report.reasons')" data-testid="report-reasons">
            <div class="wf-ful__scroll">
                <table class="wf-ful__table">
                    <tbody>
                        @foreach ($s['methods'] as $method => $orders)
                            <tr><td>{{ __('fulfilment.methods.'.$method) }}</td><td class="wf-num">{{ $orders }}</td></tr>
                        @endforeach
                        @foreach ($s['issues'] as $row)
                            <tr><td>{{ __('fulfilment.admin.issue_'.$row->kind) }}: {{ __('fulfilment.issue_reasons.'.$row->reason) }}</td><td class="wf-num">{{ $row->orders }}</td></tr>
                        @endforeach
                        @foreach ($s['cancellations'] as $row)
                            <tr>
                                <td>{{ __('fulfilment.report.cancelled_because', ['reason' => \App\Support\Localization\Label::of('cancellation_reason', $row->reason_code), 'who' => __('fulfilment.actors.'.$row->cancelled_by)]) }}
                                    @if ($row->before_approval > 0)<br><span class="wf-ful__muted">{{ __('fulfilment.report.before_approval', ['count' => $row->before_approval]) }}</span>@endif
                                </td>
                                <td class="wf-num">{{ $row->orders }}</td>
                            </tr>
                        @endforeach
                        @if ($s['methods'] === [] && $s['issues']->isEmpty() && $s['cancellations']->isEmpty())
                            <tr><td class="wf-ful__muted">{{ __('fulfilment.report.empty') }}</td></tr>
                        @endif
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    </div>

    <x-filament::section :heading="__('fulfilment.report.breakdown')" data-testid="report-breakdown" class="wf-rep__wide">
        <x-slot name="afterHeader">
            <div class="wf-ful__contacts">
                @foreach (Report::DIMENSIONS as $dimension)
                    <x-filament::button size="sm" :color="$this->dimension === $dimension ? 'primary' : 'gray'" wire:click="showBy('{{ $dimension }}')" aria-pressed="{{ $this->dimension === $dimension ? 'true' : 'false' }}">
                        {{ __('fulfilment.report.by.'.$dimension) }}
                    </x-filament::button>
                @endforeach
            </div>
        </x-slot>
        <div class="wf-ful__scroll">
            <table class="wf-ful__table">
                <thead><tr>
                    <th scope="col">{{ __('fulfilment.report.by.'.$this->dimension) }}</th>
                    <th scope="col">{{ __('fulfilment.report.orders') }}</th>
                    @foreach (['response', 'confirmed_by_store', 'timed_out', 'on_time_original', 'on_time_revised', 'preparation_delay', 'approval', 'assignment', 'travel', 'driver_waiting', 'ready_waiting'] as $key)
                        <th scope="col">{{ __("fulfilment.report.metrics.$key.short") }}</th>
                    @endforeach
                </tr></thead>
                <tbody>
                    @forelse ($this->breakdown as $row)
                        <tr wire:key="{{ $this->dimension }}-{{ $row->dimension_id }}">
                            <td><strong>{{ $row->name }}</strong></td>
                            <td class="wf-num">{{ $row->orders }}</td>
                            <td class="wf-num"><bdi>{{ Page::duration($row->response === null ? null : (float) $row->response) }}</bdi>
                                @if ($row->median_response !== null)<br><span class="wf-ful__muted">{{ __('fulfilment.report.median') }} <bdi>{{ Page::duration($row->median_response) }}</bdi></span>@endif
                            </td>
                            @foreach (['confirmed_by_store', 'timed_out', 'on_time_original', 'on_time_revised'] as $key)
                                <td class="wf-num"><bdi>{{ Page::rate((int) $row->{'hit_'.$key}, (int) $row->{'of_'.$key}) }}</bdi></td>
                            @endforeach
                            @foreach (['preparation_delay', 'approval', 'assignment', 'travel', 'driver_waiting', 'ready_waiting'] as $key)
                                <td class="wf-num"><bdi>{{ Page::duration($row->{$key} === null ? null : (float) $row->{$key}) }}</bdi></td>
                            @endforeach
                        </tr>
                    @empty
                        <tr><td colspan="13" class="wf-ful__muted">{{ __('fulfilment.report.empty') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <x-filament::pagination :paginator="$this->breakdown" />
    </x-filament::section>
</x-filament-panels::page>
