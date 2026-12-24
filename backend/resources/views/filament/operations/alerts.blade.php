@php($alerts = $getRecord()->operationalAlerts->whereNull('resolved_at'))
<div class="wf-ops-cell">
    @forelse ($alerts as $alert)
        <x-filament::badge :color="$alert->severity === \App\Models\OperationalAlert::URGENT ? 'danger' : 'warning'" icon="heroicon-m-exclamation-triangle" size="sm">
            {{ __('fulfilment.alerts.'.$alert->type) }}
        </x-filament::badge>
    @empty
        <span class="wf-ops-cell__muted">—</span>
    @endforelse
</div>
