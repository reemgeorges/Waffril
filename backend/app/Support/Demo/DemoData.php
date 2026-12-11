<?php

namespace App\Support\Demo;

use App\Exceptions\BusinessRuleException;
use App\Models\DemoRecord;
use App\Models\Driver;
use App\Models\Order;
use App\Models\PlusPlan;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Support\Testing\TestingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * WAFFRLI (2026-12-06) — how DEMO data is recognised, everywhere.
 *
 * Demo data lives next to real data (the Hama demo seeder adds demo menus to
 * the real stores). It is recognised by markers no real record can carry:
 *  - customers: e-mail at the reserved demo domain (demo.waffrli.test);
 *  - drivers: a phone in the fictional +1 202 555 range;
 *  - orders: an order number starting with "DEMO-";
 *  - catalogue rows added to real stores (products, offers, banners, …):
 *    a row in `demo_records`; whole fictional stores: a slug "demo-…".
 *
 * Isolation rules built on it:
 *  - a real customer cannot order a demo product, and a demo customer can
 *    order only demo products (App\Services\Order\CheckoutService);
 *  - demo orders are delivered by demo drivers only, real orders never by
 *    a demo driver (App\Services\Driver\DriverRecommendationService);
 *  - PLUS plans with a "demo-" code are offered to demo customers only;
 *  - reports and dashboard figures leave demo orders, payments, customers
 *    and drivers out unless WAFFRLI_DEMO_DATA_IN_REPORTS=true (default in
 *    production: false).
 */
final class DemoData
{
    public const EMAIL_DOMAIN = 'demo.waffrli.test';

    public const ORDER_PREFIX = 'DEMO-';

    /** Fictional North-American numbers (555 exchange) used by every demo customer and driver. */
    public const PHONE_PREFIX = '+1202555';

    public static function isDemoUser(?User $user): bool
    {
        return $user !== null && is_string($user->email) && str_ends_with(mb_strtolower($user->email), '@'.self::EMAIL_DOMAIN);
    }

    /**
     * Customers confined to the demo catalogue: demo-domain accounts, and
     * existing customers an admin authorised while testing mode is on
     * (App\Support\Testing\TestingMode). Everyone else is a real customer.
     */
    public static function isIsolatedCustomer(?User $user): bool
    {
        return self::isDemoUser($user) || TestingMode::isActiveTestAccount($user);
    }

    public static function isDemoDriver(?Driver $driver): bool
    {
        return $driver !== null && str_starts_with((string) $driver->phone, self::PHONE_PREFIX);
    }

    public static function isDemoPhone(?string $phone): bool
    {
        return $phone !== null && str_starts_with($phone, self::PHONE_PREFIX);
    }

    public static function isDemoOrderNumber(?string $number): bool
    {
        return $number !== null && str_starts_with($number, self::ORDER_PREFIX);
    }

    /**
     * Which of these products are demo products.
     *
     * @param  array<int|string>  $productIds
     * @return array<int, true> product id => true
     */
    public static function demoProductIds(array $productIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $productIds)));
        if ($ids === []) {
            return [];
        }
        $registered = DemoRecord::query()->where('model_type', (new Product)->getMorphClass())
            ->where('action', DemoRecord::ACTION_CREATED)->whereIn('model_id', $ids)->pluck('model_id')->all();
        $fictional = Product::withTrashed()->whereIn('id', $ids)
            ->whereHas('store', fn ($q) => $q->withTrashed()->where('slug', 'like', 'demo-%'))->pluck('id')->all();

        return array_fill_keys(array_map('intval', array_merge($registered, $fictional)), true);
    }

    /**
     * Isolation of demo orders: a real customer cannot order demo products,
     * and a demo customer can order only demo products.
     *
     * @param  array<int|string>  $productIds
     */
    public static function assertOrderable(User $user, array $productIds): void
    {
        $ids = array_values(array_unique(array_map('intval', $productIds)));
        if ($ids === []) {
            return;
        }
        $demo = self::demoProductIds($ids);
        if (self::isIsolatedCustomer($user)) {
            if (count($demo) !== count($ids)) {
                throw new BusinessRuleException(__('messages.customer.demo_account_real_product'), 422);
            }

            return;
        }
        if ($demo !== []) {
            throw new BusinessRuleException(__('messages.customer.demo_product_not_orderable'), 422);
        }
    }

    /** Whether this record was created by the demo seeder (registered in demo_records). */
    public static function isRegistered(Model $model): bool
    {
        return DemoRecord::query()->where('model_type', $model->getMorphClass())->where('model_id', $model->getKey())
            ->where('action', DemoRecord::ACTION_CREATED)->exists();
    }

    public static function isDemoStore(?Store $store): bool
    {
        return $store !== null && (str_starts_with((string) $store->slug, 'demo-'));
    }

    /** Drivers that may deliver this order: demo drivers for demo orders only, real drivers for real orders only. */
    public static function matchingDrivers(Builder $query, Order $order, string $column = 'phone'): Builder
    {
        return self::isDemoOrderNumber($order->order_number)
            ? $query->where($column, 'like', self::PHONE_PREFIX.'%')
            : $query->where($column, 'not like', self::PHONE_PREFIX.'%');
    }

    /** PLUS plans with a "demo-" code are offered to demo customers only, and only those. */
    public static function isDemoPlan(?PlusPlan $plan): bool
    {
        return $plan !== null && str_starts_with((string) $plan->code, 'demo-');
    }

    /** The PLUS plans this customer may see and request. */
    public static function plansFor(Builder $query, ?User $user): Builder
    {
        if (self::isIsolatedCustomer($user)) {
            // Demo fixtures still use their own plans. After the operator
            // archives all old plans, testing accounts can see/request the
            // same single commercial plan. Product/driver isolation is unchanged.
            if (PlusPlan::query()->where('code', 'like', 'demo-%')->where('is_active', true)->exists()) {
                return $query->where('code', 'like', 'demo-%');
            }

            return $query->where('code', PlusPlan::DEFAULT_CODE);
        }

        return $query->where('code', 'not like', 'demo-%');
    }

    /* -------------------------------------------------------------- reports */

    /** Demo data appears in dashboard and finance figures only when explicitly enabled. */
    public static function inReports(): bool
    {
        return (bool) config('waffrli.demo.include_in_reports', false);
    }

    /** Orders: leaves demo orders out of report figures (unless enabled). */
    public static function reportOrders(Builder $query, string $column = 'order_number'): Builder
    {
        return self::inReports() ? $query : $query->where($column, 'not like', self::ORDER_PREFIX.'%');
    }

    /** Rows that belong to an order (payments, refunds, status history…): demo orders left out (unless enabled). */
    public static function reportViaOrder(Builder $query, string $relation = 'order'): Builder
    {
        return self::inReports() ? $query : $query->whereHas($relation, fn (Builder $q) => $q->where('order_number', 'not like', self::ORDER_PREFIX.'%'));
    }

    /** Customers: demo customers left out (unless enabled). NULL e-mails are real customers. */
    public static function reportUsers(Builder $query, string $column = 'email'): Builder
    {
        return self::inReports() ? $query : $query->where(fn (Builder $q) => $q->whereNull($column)->orWhere($column, 'not like', '%@'.self::EMAIL_DOMAIN))
            ->where($query->getModel()->qualifyColumn('is_test_account'), false)
            ->whereNull($query->getModel()->qualifyColumn('test_authorized_at'));
    }

    /** Rows that belong to a customer (wallets, PLUS memberships…). */
    public static function reportViaUser(Builder $query, string $relation = 'user'): Builder
    {
        return self::inReports() ? $query : $query->whereHas($relation, fn (Builder $q) => self::reportUsers($q));
    }

    /** Products: demo products (registered, or in a fictional "demo-" store) left out (unless enabled). */
    public static function reportProducts(Builder $query): Builder
    {
        if (self::inReports()) {
            return $query;
        }
        $model = $query->getModel();

        return $query->whereNotIn($model->qualifyColumn('id'), DemoRecord::query()->select('model_id')
            ->where('model_type', $model->getMorphClass())->where('action', DemoRecord::ACTION_CREATED))
            ->whereDoesntHave('store', fn (Builder $q) => $q->withTrashed()->where('slug', 'like', 'demo-%'));
    }

    /** Drivers: demo drivers left out (unless enabled). */
    public static function reportDrivers(Builder $query, string $column = 'phone'): Builder
    {
        return self::inReports() ? $query : $query->where($column, 'not like', self::PHONE_PREFIX.'%');
    }

    /** Rows that belong to a driver (cash settlements…). */
    public static function reportViaDriver(Builder $query, string $relation = 'driver'): Builder
    {
        return self::inReports() ? $query : $query->whereHas($relation, fn (Builder $q) => self::reportDrivers($q));
    }
}
