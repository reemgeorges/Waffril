<div class="space-y-3">
    <p>{{ __('admin.fields.expected_amount') }}: {{ \App\Filament\Support\Fields::formatMoney($settlement->expected_amount, $settlement->currency) }}</p>
    <p>{{ __('settlement_receipts.remaining') }}: {{ \App\Filament\Support\Fields::formatMoney($settlement->remaining_amount, $settlement->currency) }}</p>
    @forelse ($receipts as $receipt)
        <div class="rounded-lg border border-gray-200 dark:border-gray-700 p-3">
            <div class="font-semibold">{{ __('settlement_receipts.kind_'.$receipt->kind) }} — {{ \App\Filament\Support\Fields::formatMoney($receipt->amount, $settlement->currency) }}</div>
            <div class="text-sm">{{ \App\Support\Time\AdminTimezone::format($receipt->created_at, \App\Filament\Support\TableDefaults::dateTimeFormat()) }} · {{ $receipt->admin?->name ?? '—' }}</div>
            @if ($receipt->note)<p class="text-sm">{{ $receipt->note }}</p>@endif
        </div>
    @empty
        <p>{{ __('settlement_receipts.no_receipts') }}</p>
    @endforelse
</div>
