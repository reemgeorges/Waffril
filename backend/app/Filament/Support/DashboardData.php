<?php

namespace App\Filament\Support;

use App\Models\DemoRecord;
use App\Support\Demo\DemoData;
use App\Support\Testing\TestingMode;
use Illuminate\Database\Eloquent\Builder;

/** Dashboard-only scope. Never change the global accounting/report settings. */
final class DashboardData
{
    public const SESSION_KEY = 'waffrli.dashboard_scope';

    public static function scope(): string
    {
        $scope = session()->get(self::SESSION_KEY);
        if (in_array($scope, ['real', 'demo', 'all'], true)) {
            return $scope;
        }

        return DemoData::inReports() || TestingMode::enabled() ? 'all' : 'real';
    }

    public static function reportOrders(Builder $query): Builder
    {
        $scope = self::scope();

        return $scope === 'all' ? $query : $query->where('order_number', $scope === 'demo' ? 'like' : 'not like', DemoData::ORDER_PREFIX.'%');
    }

    public static function reportViaOrder(Builder $query, string $relation = 'order'): Builder
    {
        return self::scope() === 'all' ? $query : $query->whereHas($relation, fn (Builder $q) => self::reportOrders($q));
    }

    public static function reportUsers(Builder $query): Builder
    {
        $scope = self::scope();
        if ($scope === 'all') {
            return $query;
        }

        $email = $query->getModel()->qualifyColumn('email');
        $isTest = $query->getModel()->qualifyColumn('is_test_account');
        $authorised = $query->getModel()->qualifyColumn('test_authorized_at');
        if ($scope === 'demo') {
            return $query->where(fn (Builder $q) => $q->where($email, 'like', '%@'.DemoData::EMAIL_DOMAIN)
                ->orWhere($isTest, true)->orWhereNotNull($authorised));
        }

        return $query->where(fn (Builder $q) => $q->whereNull($email)->orWhere($email, 'not like', '%@'.DemoData::EMAIL_DOMAIN))
            ->where($isTest, false)->whereNull($authorised);
    }

    public static function reportViaUser(Builder $query, string $relation = 'user'): Builder
    {
        return self::scope() === 'all' ? $query : $query->whereHas($relation, fn (Builder $q) => self::reportUsers($q));
    }

    public static function reportDrivers(Builder $query): Builder
    {
        $scope = self::scope();

        return $scope === 'all' ? $query : $query->where('phone', $scope === 'demo' ? 'like' : 'not like', DemoData::PHONE_PREFIX.'%');
    }

    public static function reportViaDriver(Builder $query, string $relation = 'driver'): Builder
    {
        return self::scope() === 'all' ? $query : $query->whereHas($relation, fn (Builder $q) => self::reportDrivers($q));
    }

    public static function reportProducts(Builder $query): Builder
    {
        $scope = self::scope();
        if ($scope === 'all') {
            return $query;
        }

        $model = $query->getModel();
        $ids = DemoRecord::query()->select('model_id')
            ->where('model_type', $model->getMorphClass())->where('action', DemoRecord::ACTION_CREATED);
        $id = $model->qualifyColumn('id');
        $demoStore = fn (Builder $q) => $q->withTrashed()->where('slug', 'like', 'demo-%');

        return $scope === 'demo'
            ? $query->where(fn (Builder $q) => $q->whereIn($id, $ids)->orWhereHas('store', $demoStore))
            : $query->whereNotIn($id, $ids)->whereDoesntHave('store', $demoStore);
    }
}
