@php($fmt = fn ($v) => \App\Services\Plus\StorePlusDiscounts::clean((string) $v))
<div class="space-y-3" data-testid="participating-stores">
    @forelse ($discounts as $discount)
        <div class="flex items-center justify-between gap-3 rounded-lg border border-gray-200 px-3 py-2 dark:border-white/10">
            <span class="font-medium text-gray-950 dark:text-white">{{ $discount->store?->name }}</span>
            <span class="rounded-full bg-amber-100 px-2 py-0.5 text-sm font-semibold text-amber-800 dark:bg-amber-500/20 dark:text-amber-300" dir="ltr">
                −{{ $discount->discount_type === 'percent' ? $fmt($discount->discount_value).'%' : \App\Filament\Support\Fields::catalogMoney($discount->discount_value) }}
            </span>
        </div>
    @empty
        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('admin.plus.participating_stores_empty') }}</p>
    @endforelse
    <a href="{{ $editUrl }}" class="text-sm font-medium text-primary-600 hover:underline dark:text-primary-400">{{ __('admin.plus.participating_stores_hint') }}</a>
</div>
