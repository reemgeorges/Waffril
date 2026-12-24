{{-- WAFFRLI (2026-12-26, phase 6) — order operations center. The tiles are
     buttons that choose the group shown in the table below. --}}
<x-filament-panels::page>
    <nav class="wf-ops" aria-label="{{ __('fulfilment.admin.operations_title') }}" data-testid="operations-groups">
        @php($counts = $this->counts)
        <button type="button" wire:click="showGroup('all')" class="wf-ops__tile" data-tone="success" data-state="{{ $counts['all'] > 0 ? 'open' : 'clear' }}"
            aria-pressed="{{ $group === 'all' ? 'true' : 'false' }}" data-testid="group-all">
            <span class="wf-ops__label">{{ __('fulfilment.admin.groups.all') }}</span>
            <span class="wf-ops__count wf-num">{{ $counts['all'] }}</span>
        </button>
        @foreach (\App\Services\Fulfilment\OperationsBoard::GROUPS as $key => $tone)
            <button type="button" wire:click="showGroup('{{ $key }}')" class="wf-ops__tile" data-tone="{{ $tone }}" data-state="{{ $counts[$key] > 0 ? 'open' : 'clear' }}"
                aria-pressed="{{ $group === $key ? 'true' : 'false' }}" data-testid="group-{{ $key }}">
                <span class="wf-ops__label">{{ __('fulfilment.admin.groups.'.$key) }}</span>
                <span class="wf-ops__count wf-num">{{ $counts[$key] }}</span>
            </button>
        @endforeach
    </nav>

    <div class="wf-ops-table">{{ $this->table }}</div>
</x-filament-panels::page>
