@php($km = fn ($m) => number_format((int) $m / 1000, 2).' km')
<div class="space-y-4 text-sm">
    <div class="grid grid-cols-1 gap-2 sm:grid-cols-3">
        @foreach (['delivery_m' => 'delivery_total', 'return_m' => 'return_total', 'total_m' => 'distance_total'] as $key => $label)
            <div class="rounded-lg border p-3 dark:border-gray-700"><div>{{ __('admin.drivers.'.$label) }}</div><div class="text-lg font-semibold" dir="ltr">{{ $km($report['trips'][$key]) }}</div></div>
        @endforeach
    </div>
    @if ($report['trips']['incomplete_trips'])<p>{{ __('admin.drivers.distance_incomplete', ['count' => $report['trips']['incomplete_trips']]) }}</p>@endif
    <h3 class="font-semibold">{{ __('admin.drivers.gps_movement') }}</h3>
    <div class="text-gray-500 dark:text-gray-400">{{ $report['dates'][0] }} — {{ $report['dates'][1] }} · {{ __('driver_movement.notice') }}</div>
    @if (!$report['totals']['segments'])
        <div class="rounded-lg border p-3 dark:border-gray-700">{{ __('driver_movement.no_data') }}</div>
    @endif
    <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
        @foreach (['total_m', 'on_order_m', 'idle_m', 'transition_m'] as $key)
            <div class="rounded-lg border p-3 dark:border-gray-700"><div>{{ __('driver_movement.'.$key) }}</div><div class="text-lg font-semibold" dir="ltr">{{ $report['totals']['segments'] ? $km($report['totals'][$key]) : '—' }}</div></div>
        @endforeach
        <div class="rounded-lg border p-3 dark:border-gray-700">{{ __('driver_movement.observed_hours') }}: <b>{{ number_format($report['totals']['observed_seconds'] / 3600, 2) }}</b></div>
        <div class="rounded-lg border p-3 dark:border-gray-700">{{ __('driver_movement.completed') }}: <b>{{ $report['completed'] }}</b></div>
        <div class="rounded-lg border p-3 dark:border-gray-700">{{ __('driver_movement.segments') }}: <b>{{ $report['totals']['segments'] }}</b></div>
        <div class="rounded-lg border p-3 dark:border-gray-700">{{ __('driver_movement.gaps') }}: <b>{{ $report['totals']['gaps'] }}</b></div>
    </div>
    <h3 class="font-semibold">{{ __('driver_movement.daily') }}</h3>
    <div class="overflow-x-auto"><table class="w-full text-start">
        <thead><tr class="border-b dark:border-gray-700"><th class="p-2">{{ __('driver_movement.date') }}</th><th class="p-2">{{ __('driver_movement.total_m') }}</th><th class="p-2">{{ __('driver_movement.on_order_m') }}</th><th class="p-2">{{ __('driver_movement.idle_m') }}</th><th class="p-2">{{ __('driver_movement.transition_m') }}</th></tr></thead>
        <tbody>@forelse ($report['daily'] as $day)<tr class="border-b dark:border-gray-700"><td class="p-2">{{ $day->business_date }}</td>@foreach (['total_m','on_order_m','idle_m','transition_m'] as $key)<td class="p-2" dir="ltr">{{ $day->segments ? $km($day->{$key}) : '—' }}</td>@endforeach</tr>@empty<tr><td colspan="5" class="p-2">{{ __('driver_movement.no_data') }}</td></tr>@endforelse</tbody>
    </table></div>
    <h3 class="font-semibold">{{ __('driver_movement.order_title') }}</h3>
    <p class="text-gray-500 dark:text-gray-400">{{ __('driver_movement.shared_notice') }}</p>
    <div class="overflow-x-auto"><table class="w-full text-start">
        <thead><tr class="border-b dark:border-gray-700"><th class="p-2">{{ __('admin.fields.order_number') }}</th><th class="p-2">{{ __('driver_movement.to_pickup_m') }}</th><th class="p-2">{{ __('driver_movement.to_customer_m') }}</th><th class="p-2">{{ __('driver_movement.total_m') }}</th><th class="p-2">{{ __('driver_movement.shared_m') }}</th></tr></thead>
        <tbody>@forelse ($report['orders'] as $order)<tr class="border-b dark:border-gray-700"><td class="p-2">{{ $order->order_number }}</td><td class="p-2" dir="ltr">{{ $km($order->to_pickup_m) }}</td><td class="p-2" dir="ltr">{{ $km($order->to_customer_m) }}</td><td class="p-2" dir="ltr">{{ $km($order->to_pickup_m + $order->to_customer_m) }}</td><td class="p-2" dir="ltr">{{ $km($order->shared_m) }}</td></tr>@empty<tr><td colspan="5" class="p-2">{{ __('driver_movement.no_data') }}</td></tr>@endforelse</tbody>
    </table></div>
    @if ($report['truncated'])<p>{{ __('driver_movement.truncated') }}</p>@endif
</div>
