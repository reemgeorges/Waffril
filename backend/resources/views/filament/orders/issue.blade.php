{{-- An open store rejection or problem, with whom to call. --}}
@php($store = $order->branch?->store)
<div class="wf-ful__issue" data-testid="open-issue">
    <strong>{{ __('fulfilment.admin.issue_'.$issue->kind) }}: {{ __('fulfilment.issue_reasons.'.$issue->reason) }}</strong>
    @if ($name = $issue->affectedName())
        <span>{{ __('fulfilment.admin.affected') }}: {{ $name[app()->getLocale()] ?? reset($name) }}</span>
    @endif
    @if ($issue->note)
        <span>{{ $issue->note }}</span>
    @endif
    <span class="wf-ful__contacts">
        @if ($store?->contact_phone)
            <a class="wf-link" href="tel:{{ $store->contact_phone }}">{{ __('fulfilment.admin.call_store') }} <span dir="ltr">{{ $store->contact_phone }}</span></a>
        @endif
        @if ($order->user?->phone)
            <a class="wf-link" href="tel:{{ $order->user->phone }}">{{ __('fulfilment.admin.call_customer') }} <span dir="ltr">{{ $order->user->phone }}</span></a>
        @endif
    </span>
</div>
