<?php

namespace App\Services\Testing;

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\City;
use App\Models\DeliveryArea;
use App\Models\DeliveryFeeRule;
use App\Models\DemoRecord;
use App\Models\Driver;
use App\Models\PaymentMethod;
use App\Models\PlusPlan;
use App\Models\Product;
use App\Models\User;
use App\Support\Demo\DemoData;
use App\Support\Settings\PlatformSettings;
use App\Support\Testing\TestingMode;

/**
 * WAFFRLI (2026-12-07) — READ-ONLY audit of everything that can stop a test
 * account from completing an order with the demo catalogue. It changes
 * nothing. Each check is [key, ok, detail]; detail never holds a phone number.
 */
final class TestingReadiness
{
    /** @return list<array{key: string, ok: bool, detail: string}> */
    public static function checks(): array
    {
        $checks = [];
        $add = function (string $key, bool $ok, string $detail) use (&$checks) {
            $checks[] = ['key' => $key, 'ok' => $ok, 'detail' => $detail];
        };

        $add('platform_accepting', (bool) PlatformSettings::get('orders.accepting_new'), 'orders.accepting_new');
        $add('testing_mode', TestingMode::enabled(), TestingMode::enabled() ? 'on' : 'off');
        $add('branch_bypass', true, TestingMode::bypassesBranchAvailability() ? 'on (explicit override)' : 'off (normal branch hours)');

        $accounts = User::query()->where('is_test_account', true);
        $usable = (clone $accounts)->where('is_active', true)->where('account_status', User::ACCOUNT_ACTIVE)->get();
        $add('test_accounts', $usable->isNotEmpty(), $usable->count().' usable of '.$accounts->count());
        $noAddress = $usable->filter(fn (User $u) => ! $u->addresses()->where('is_default', true)->exists())->count();
        $add('test_accounts_have_default_address', $noAddress === 0, $noAddress.' without a default address');

        $demoProducts = DemoRecord::query()->where('model_type', (new Product)->getMorphClass())->where('action', DemoRecord::ACTION_CREATED)->pluck('model_id');
        $sold = BranchProduct::query()->whereIn('product_id', $demoProducts)->where('is_available', true)->count();
        $add('demo_products_sold', $sold > 0, $demoProducts->count().' demo products, '.$sold.' available branch prices');

        $drivers = Driver::query()->where('phone', 'like', DemoData::PHONE_PREFIX.'%');
        $available = (clone $drivers)->where('is_active', true)->where('availability', Driver::AVAILABILITY_AVAILABLE)->count();
        $add('demo_drivers_available', $available > 0, $available.' available of '.$drivers->count().' demo drivers');

        $add('cash_method', PaymentMethod::query()->where('code', PaymentMethod::CODE_CASH)->where('is_active', true)->exists(), 'cash on delivery');
        $add('demo_plus_plans', PlusPlan::query()->where('code', 'like', 'demo-%')->where('is_active', true)->exists(), 'demo PLUS plans');

        // Cities where demo products are sold: delivery coverage and fees.
        $cityIds = Branch::query()->where('is_active', true)
            ->whereIn('id', BranchProduct::query()->whereIn('product_id', $demoProducts)->select('branch_id'))->distinct()->pluck('city_id');
        foreach (City::query()->whereIn('id', $cityIds)->get() as $city) {
            $areas = DeliveryArea::query()->where('city_id', $city->id)->where('is_active', true)->count();
            $rules = DeliveryFeeRule::query()->where('city_id', $city->id)->where('is_active', true)->count();
            $add('delivery_coverage:'.$city->id, $areas > 0 && $rules > 0, ($city->getTranslation('name', 'en') ?: '#'.$city->id).": {$areas} areas, {$rules} fee rules");
        }
        if ($cityIds->isEmpty()) {
            $add('delivery_coverage', false, 'no city sells demo products');
        }

        // Informational: real branch state is bypassed only for test accounts.
        $accepting = Branch::query()->where('is_active', true)->where('is_accepting_orders', true)->count();
        $add('branches_accepting_orders', true, $accepting.' branches accept orders (test accounts '.(TestingMode::bypassesBranchAvailability() ? 'ignore' : 'respect').' this)');

        return $checks;
    }

    public static function ready(): bool
    {
        return collect(self::checks())->every(fn ($check) => $check['ok']);
    }
}
