<?php

namespace App\Filament\Resources\Orders\Support;

use App\Models\Admin;
use App\Models\Driver;
use App\Models\Order;
use App\Models\OrderFulfilmentEvent;
use App\Models\StoreAccount;
use App\Support\Time\AdminTimezone;
use Illuminate\Support\Carbon;

/**
 * WAFFRLI (2026-12-26, phase 6) — the "Store and preparation" panel of the
 * order page: persisted times only, plus the append-only timeline. A time
 * that was never recorded is shown as missing, never estimated.
 */
final class FulfilmentPanel
{
    /** @return array<string, mixed> */
    public static function data(Order $order): array
    {
        $f = $order->fulfilment;
        $time = fn (?Carbon $at) => $at !== null ? AdminTimezone::local($at)->format('H:i:s') : null;
        $facts = array_filter([
            'approved_at' => $time($f->approved_at),
            'confirmation_deadline' => $f->isAppMode() ? $time($f->confirmation_deadline_at) : null,
            'confirmed_at' => $time($f->confirmed_at),
            'original_ready_at' => $time($f->original_ready_at),
            'current_ready_at' => $f->estimate_changes > 0 ? $time($f->current_ready_at) : null,
            'ready_at' => $time($f->ready_at),
            'store_arrived_at' => $time($f->store_arrived_at),
            'pickup_authorized_at' => $time($f->pickup_authorized_at),
            'collected_at' => $time($f->collected_at),
        ], fn ($v) => $v !== null);

        return [
            'f' => $f,
            'order' => $order,
            'issue' => $order->openIssue,
            'alerts' => $order->operationalAlerts->whereNull('resolved_at')->values(),
            'facts' => $facts,
            'method' => $f->confirmation_method !== null ? __('fulfilment.methods.'.$f->confirmation_method) : null,
            'without_ready' => (bool) $f->collected_without_ready,
        ];
    }

    /** @return list<array{at: string, label: string, actor: string, detail: ?string}> newest last */
    public static function timeline(Order $order): array
    {
        $events = OrderFulfilmentEvent::query()->where('order_id', $order->id)->orderBy('id')->limit(300)->get();
        $names = [];
        foreach (['admin' => Admin::class, 'store' => StoreAccount::class, 'driver' => Driver::class] as $type => $model) {
            $ids = $events->where('actor_type', $type)->pluck('actor_id')->merge($type === 'driver' ? $events->pluck('driver_id') : [])->filter()->unique();
            $names[$type] = $ids->isEmpty() ? collect() : $model::query()->withoutGlobalScopes()->whereIn('id', $ids)->pluck('name', 'id');
        }

        return $events->map(function (OrderFulfilmentEvent $e) use ($names) {
            $time = fn (?Carbon $at) => $at !== null ? AdminTimezone::local($at)->format('H:i') : null;

            return [
                'at' => AdminTimezone::local($e->created_at)->format('H:i:s'),
                'label' => __('fulfilment.events.'.$e->type),
                'actor' => trim(__('fulfilment.actors.'.$e->actor_type).($e->actor_id && isset($names[$e->actor_type][$e->actor_id]) ? ' · '.$names[$e->actor_type][$e->actor_id] : '')),
                'detail' => collect([
                    $e->new_ready_at !== null ? ($e->previous_ready_at !== null ? $time($e->previous_ready_at).' → ' : '').$time($e->new_ready_at) : null,
                    $e->driver_id && $e->actor_type !== 'driver' ? ($names['driver'][$e->driver_id] ?? null) : null,
                    $e->reason ? (trans()->has('fulfilment.issue_reasons.'.$e->reason) ? __('fulfilment.issue_reasons.'.$e->reason) : $e->reason) : null,
                ])->filter()->implode(' · ') ?: null,
            ];
        })->all();
    }
}
