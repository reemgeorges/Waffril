@php($km = fn ($m) => number_format((int) $m / 1000, 2).' km')
<div class="space-y-3 text-sm">
    <div>{{ __('driver_movement.quoted') }}: <b dir="ltr">{{ $record->delivery_distance_km === null ? '—' : number_format((float) $record->delivery_distance_km, 2).' km' }}</b></div>
    @if (!$report['segments'])
        <p>{{ __('driver_movement.no_data') }}</p>
    @else
        <div>{{ __('driver_movement.to_pickup_m') }}: <b dir="ltr">{{ $km($report['to_pickup_m']) }}</b></div>
        <div>{{ __('driver_movement.to_customer_m') }}: <b dir="ltr">{{ $km($report['to_customer_m']) }}</b></div>
        <div>{{ __('driver_movement.total_m') }}: <b dir="ltr">{{ $km($report['to_pickup_m'] + $report['to_customer_m']) }}</b></div>
        <div>{{ __('driver_movement.shared_m') }}: <b dir="ltr">{{ $km($report['shared_m']) }}</b></div>
        @foreach ($report['rows'] as $row)
            <div class="border-t pt-2 dark:border-gray-700">{{ $row->name }} (#{{ $row->driver_id }}) — <b dir="ltr">{{ $km($row->to_pickup_m + $row->to_customer_m) }}</b></div>
        @endforeach
    @endif
    <p class="text-gray-500 dark:text-gray-400">{{ __('driver_movement.notice').__('messages.sentence_separator').__('driver_movement.shared_notice') }}</p>
</div>
