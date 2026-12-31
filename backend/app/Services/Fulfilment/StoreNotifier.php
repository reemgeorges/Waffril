<?php

namespace App\Services\Fulfilment;

use App\Events\Realtime\StoreOrderChanged;
use App\Events\Realtime\StoreOrderPacked;
use App\Models\Order;
use App\Models\OrderFulfilment;
use App\Models\StoreAccount;
use App\Notifications\StoreOrderUpdate;
use App\Services\Realtime\Notify;
use App\Services\Realtime\Realtime;
use App\Services\StoreApp\StoreAppAccess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * WAFFRLI (2026-12-26, phase 6) — everything the Store Application is told
 * about an order. The audience is resolved when the event happens: usable
 * accounts whose scope covers the branch, each on its own private channel
 * (there is no branch channel), so an account that lost access receives
 * nothing more. Orders processed manually are never announced to a store.
 */
final class StoreNotifier
{
    /** @return Collection<int, StoreAccount> */
    private static function audience(OrderFulfilment $f): Collection
    {
        $access = app(StoreAppAccess::class);
        $branch = $f->branch;
        if ($branch === null || ! $branch->store_app_enabled || ! $f->store?->store_app_enabled) {
            return collect();
        }

        return $access->accountsFor((int) $f->store_id, (int) $f->branch_id)->orderBy('id')->get();
    }

    /**
     * Stored notification + push + live refresh.
     *
     * @param  string  $occurrence  distinguishes repetitions of the same kind (request number, revision, driver)
     */
    public static function order(Order $order, OrderFulfilment $f, string $kind, string $occurrence = '1', bool $includeTakenOver = true): void
    {
        if (! $f->isAppMode() || (! $includeTakenOver && $f->taken_over_at !== null)) {
            return;
        }
        $accounts = self::audience($f);
        foreach ($accounts as $account) {
            Notify::send($account, new StoreOrderUpdate($kind, $order, $f, $occurrence, (int) $account->id));
        }
        self::changed($order, $f, $kind, $accounts);
    }

    /** The confirmation request, marked as delivered to the queue once it was. */
    public static function requested(Order $order, OrderFulfilment $f): void
    {
        self::order($order, $f, 'new_order', 'r'.$f->request_count);
        $id = (int) $f->id;
        $request = (int) $f->request_count;
        DB::afterCommit(fn () => OrderFulfilment::query()->whereKey($id)->where('request_count', $request)->whereNull('request_notified_at')->update(['request_notified_at' => now()]));
    }

    /** Live refresh only (no stored notification, no push). */
    public static function changed(Order $order, OrderFulfilment $f, string $kind, ?Collection $accounts = null): void
    {
        if (! $f->isAppMode()) {
            return;
        }
        $accounts ??= self::audience($f);
        if ($accounts->isNotEmpty()) {
            Realtime::publish(StoreOrderChanged::for($order, $f, $kind, $accounts->modelKeys()));
        }
    }

    /**
     * 2027-01-04: packing marks. Live only: no stored notification, no push, no administration event.
     *
     * @param  list<array{item_id: int, index: ?int, packed: bool}>  $lines
     */
    public static function packed(Order $order, OrderFulfilment $f, array $lines): void
    {
        $accounts = self::audience($f);
        if ($accounts->isNotEmpty()) {
            Realtime::publish(StoreOrderPacked::for($order, $f, $lines, $accounts->modelKeys()));
        }
    }
}
