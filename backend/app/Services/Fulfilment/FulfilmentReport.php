<?php

namespace App\Services\Fulfilment;

use App\Models\Branch;
use App\Models\Driver;
use App\Models\OrderFulfilment;
use App\Models\OrderIssue;
use App\Models\Store;
use App\Support\Time\AdminTimezone;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Pagination\Paginator as PageResolver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * WAFFRLI (2026-12-26, phase 6) — operational reports from the persisted
 * order_fulfilments timestamps. Read-only.
 *
 * Population: orders CREATED inside the chosen period that entered the
 * preparation workflow (they have a fulfilment row; earlier orders have none
 * and are never given one). A metric uses only the orders that have every
 * timestamp it needs, and says how many that was: a missing value is left
 * out, never counted as zero. Definitions: lang fulfilment.report.metrics.*
 * and docs/waffrli/store-application.md (section 9).
 */
class FulfilmentReport
{
    public const EXPORT_LIMIT = 10000;

    public const DIMENSIONS = ['store', 'branch', 'driver'];

    /** Metric => who the time belongs to. */
    public const DURATIONS = [
        'approval' => 'admin', 'admin_after_timeout' => 'admin',
        'response' => 'store', 'original_estimate' => 'store', 'revised_estimate' => 'store', 'actual_preparation' => 'store', 'preparation_delay' => 'store',
        'assignment' => 'driver', 'ready_without_driver' => 'driver', 'travel' => 'driver', 'ready_waiting' => 'driver',
        'driver_waiting' => 'store', 'customer_waiting' => 'all', 'total' => 'all',
    ];

    public const RATES = ['confirmed_by_store', 'rejected', 'timed_out', 'intervention', 'on_time_original', 'on_time_revised', 'extended', 'collected_without_ready'];

    /** @param array{from: CarbonInterface, until: CarbonInterface, store_id?: ?int, branch_id?: ?int, driver_id?: ?int, mode?: ?string, method?: ?string, statuses?: list<string>} $filters `until` is exclusive (UTC) */
    public function __construct(private readonly array $filters) {}

    /**
     * @return array{orders: int, pickup_orders: int, collected: int, cancelled: int, extensions: ?float,
     *     durations: array<string, array{seconds: ?float, orders: int}>, median_response: ?float,
     *     rates: array<string, array{count: int, of: int}>, methods: array<string, int>}
     */
    public function summary(): array
    {
        $query = $this->orders()->selectRaw('COUNT(*) AS orders')
            ->selectRaw("SUM(CASE WHEN o.fulfillment_method = 'pickup' THEN 1 ELSE 0 END) AS pickup_orders")
            ->selectRaw('SUM(CASE WHEN f.collected_at IS NOT NULL THEN 1 ELSE 0 END) AS collected')
            ->selectRaw("SUM(CASE WHEN o.status = 'cancelled' THEN 1 ELSE 0 END) AS cancelled")
            ->selectRaw('AVG(CASE WHEN f.confirmed_at IS NOT NULL THEN f.estimate_changes END) AS extensions');
        foreach ($this->durationSql() as $key => $sql) {
            $query->selectRaw("AVG({$sql}) AS avg_{$key}, COUNT({$sql}) AS n_{$key}");
        }
        foreach ($this->rateSql() as $key => [$hit, $base]) {
            $query->selectRaw("SUM(CASE WHEN {$base} AND {$hit} THEN 1 ELSE 0 END) AS hit_{$key}, SUM(CASE WHEN {$base} THEN 1 ELSE 0 END) AS of_{$key}");
        }
        $row = (array) $query->first();

        return [
            'orders' => (int) $row['orders'], 'pickup_orders' => (int) $row['pickup_orders'], 'collected' => (int) $row['collected'], 'cancelled' => (int) $row['cancelled'],
            'extensions' => $row['extensions'] === null ? null : round((float) $row['extensions'], 2),
            'durations' => collect(self::DURATIONS)->map(fn ($owner, string $key) => ['seconds' => self::number($row["avg_{$key}"]), 'orders' => (int) $row["n_{$key}"]])->all(),
            'median_response' => $this->medianResponse()->first()?->median,
            'rates' => collect(self::RATES)->mapWithKeys(fn (string $key) => [$key => ['count' => (int) $row["hit_{$key}"], 'of' => (int) $row["of_{$key}"]]])->all(),
            'methods' => $this->orders()->whereNotNull('f.confirmed_at')->groupBy('f.confirmation_method')->orderByRaw('COUNT(*) DESC')
                ->selectRaw('f.confirmation_method AS method, COUNT(*) AS orders')->pluck('orders', 'method')->map(fn ($n) => (int) $n)->all(),
        ];
    }

    /**
     * Cancelled orders by reason: also orders cancelled before approval, which
     * never entered the workflow (unless a processing mode is chosen).
     *
     * @return Collection<int, object{reason_code: string, cancelled_by: string, orders: int, before_approval: int}>
     */
    public function cancellations(): Collection
    {
        return $this->filtered(DB::table('order_cancellations as c')->join('orders as o', 'o.id', '=', 'c.order_id')->leftJoin('order_fulfilments as f', 'f.order_id', '=', 'o.id'))
            ->groupBy('c.reason_code', 'c.cancelled_by')->orderByRaw('COUNT(*) DESC')->orderBy('c.reason_code')
            ->selectRaw('c.reason_code, c.cancelled_by, COUNT(*) AS orders, SUM(CASE WHEN f.id IS NULL THEN 1 ELSE 0 END) AS before_approval')->get();
    }

    /** What the stores answered when they could not prepare an order. @return Collection<int, object{kind: string, reason: string, orders: int}> */
    public function issues(): Collection
    {
        return $this->orders()->join('order_issues as i', 'i.order_id', '=', 'o.id')->groupBy('i.kind', 'i.reason')
            ->orderByRaw('COUNT(*) DESC')->orderBy('i.reason')->selectRaw('i.kind, i.reason, COUNT(*) AS orders')->get();
    }

    /** One line per store, branch or driver, busiest first. */
    public function breakdown(string $dimension, int $perPage = 15, ?int $page = null): LengthAwarePaginator
    {
        $dimension = in_array($dimension, self::DIMENSIONS, true) ? $dimension : 'store';
        $column = $this->dimensionColumn($dimension);
        $durations = $this->durationSql();
        $rates = $this->rateSql();
        $query = $this->orders()->whereNotNull($column)->groupBy($column)->selectRaw("{$column} AS dimension_id, COUNT(*) AS orders");
        foreach (['approval', 'response', 'preparation_delay', 'assignment', 'travel', 'driver_waiting', 'ready_waiting'] as $key) {
            $query->selectRaw("AVG({$durations[$key]}) AS {$key}");
        }
        foreach (['confirmed_by_store', 'timed_out', 'on_time_original', 'on_time_revised'] as $key) {
            [$hit, $base] = $rates[$key];
            $query->selectRaw("SUM(CASE WHEN {$base} AND {$hit} THEN 1 ELSE 0 END) AS hit_{$key}, SUM(CASE WHEN {$base} THEN 1 ELSE 0 END) AS of_{$key}");
        }
        $total = (int) $this->orders()->whereNotNull($column)->distinct()->count($column);
        $page = max(1, $page ?? PageResolver::resolveCurrentPage());
        $rows = $query->orderByRaw('COUNT(*) DESC')->orderBy($column)->forPage($page, $perPage)->get();

        $ids = $rows->pluck('dimension_id')->map(fn ($id) => (int) $id)->all();
        $names = match ($dimension) {
            'store' => Store::query()->withTrashed()->whereIn('id', $ids)->get(['id', 'name'])->mapWithKeys(fn (Store $s) => [$s->id => $s->name]),
            'branch' => Branch::query()->withTrashed()->with(['store' => fn ($q) => $q->withTrashed()])->whereIn('id', $ids)->get(['id', 'name', 'store_id'])
                ->mapWithKeys(fn (Branch $b) => [$b->id => $b->store?->name.' · '.$b->name]),
            'driver' => Driver::query()->withTrashed()->whereIn('id', $ids)->pluck('name', 'id'),
        };
        $medians = $this->medianResponse($column, $ids)->pluck('median', 'dimension_id');
        foreach ($rows as $row) {
            $row->name = $names[(int) $row->dimension_id] ?? '#'.$row->dimension_id;
            $row->median_response = $medians[$row->dimension_id] ?? null;
        }

        return new Paginator($rows, $total, $perPage, $page, ['path' => PageResolver::resolveCurrentPath()]);
    }

    /** Orders in the export (one row each); more than EXPORT_LIMIT is refused by the page. */
    public function count(): int
    {
        return $this->orders()->count();
    }

    /** Writes the CSV (UTF-8 with BOM, times in the administrator's timezone) to $write(string). */
    public function export(callable $write): void
    {
        $line = function (array $cells) use ($write): void {
            $handle = fopen('php://temp', 'r+');
            fputcsv($handle, array_map(self::csvCell(...), $cells), escape: '');
            rewind($handle);
            $write(stream_get_contents($handle));
            fclose($handle);
        };
        $durations = $this->durationSql();
        $times = ['approved_at', 'first_requested_at', 'first_response_at', 'confirmed_at', 'original_ready_at', 'current_ready_at', 'ready_at', 'first_assigned_at', 'store_arrived_at', 'collected_at'];

        $write("\xEF\xBB\xBF");
        $line([
            __('admin.fields.order_number'), __('admin.fields.store'), __('admin.fields.branch'), __('admin.table.driver'), __('admin.fields.status'),
            __('fulfilment.admin.processing_mode'), __('fulfilment.facts.method'), __('admin.fields.created_at'),
            ...array_map(fn (string $c) => __('fulfilment.report.columns.'.$c), $times),
            ...array_map(fn (string $k) => __('fulfilment.report.metrics.'.$k.'.label').' ('.__('fulfilment.admin.minutes_short').')', array_keys($durations)),
            __('fulfilment.report.columns.estimate_changes'), __('fulfilment.report.columns.timeouts'), __('admin.pickup.method'),
        ]);

        $stores = Store::query()->withTrashed()->get(['id', 'name'])->mapWithKeys(fn (Store $s) => [$s->id => $s->name]);
        $branches = Branch::query()->withTrashed()->get(['id', 'name'])->mapWithKeys(fn (Branch $b) => [$b->id => $b->name]);
        $drivers = Driver::query()->withTrashed()->pluck('name', 'id');
        $query = $this->orders()->select(['o.id', 'o.order_number', 'o.status', 'o.driver_id', 'o.created_at', 'f.store_id', 'f.branch_id', 'f.processing_mode', 'f.confirmation_method', 'f.estimate_changes', 'f.timeout_count', 'o.fulfillment_method'])
            ->addSelect(array_map(fn (string $c) => 'f.'.$c, $times));
        foreach ($durations as $key => $sql) {
            $query->selectRaw("{$sql} AS d_{$key}");
        }
        foreach ($query->lazyById(500, 'o.id', 'id') as $row) {
            $line([
                $row->order_number, $stores[$row->store_id] ?? null, $branches[$row->branch_id] ?? null, $drivers[$row->driver_id] ?? null, __('admin.order_status.'.$row->status),
                __('fulfilment.modes.'.$row->processing_mode), $row->confirmation_method ? __('fulfilment.methods.'.$row->confirmation_method) : null, self::time($row->created_at),
                ...array_map(fn (string $c) => self::time($row->{$c}), $times),
                ...array_map(fn (string $k) => $row->{'d_'.$k} === null ? null : round($row->{'d_'.$k} / 60, 1), array_keys($durations)),
                $row->estimate_changes, $row->timeout_count, __('fulfilment.fulfillment_methods.'.$row->fulfillment_method),
            ]);
        }
    }

    /* ------------------------------------------------------------------
     * SQL.
     * ------------------------------------------------------------------ */

    protected function orders(): Builder
    {
        return $this->filtered(DB::table('orders as o')->join('order_fulfilments as f', 'f.order_id', '=', 'o.id'));
    }

    protected function filtered(Builder $query): Builder
    {
        $f = $this->filters;

        return $query->where('o.created_at', '>=', $f['from'])->where('o.created_at', '<', $f['until'])
            ->when($f['branch_id'] ?? null, fn (Builder $q, $id) => $q->where('o.branch_id', $id))
            ->when($f['store_id'] ?? null, fn (Builder $q, $id) => $q->whereIn('o.branch_id', DB::table('branches')->select('id')->where('store_id', $id)))
            ->when($f['driver_id'] ?? null, fn (Builder $q, $id) => $q->where('o.driver_id', $id))
            ->when($f['mode'] ?? null, fn (Builder $q, $mode) => $q->where('f.processing_mode', $mode))
            ->when($f['method'] ?? null, fn (Builder $q, $method) => $q->where('o.fulfillment_method', $method))
            ->when($f['statuses'] ?? null, fn (Builder $q, $statuses) => $q->whereIn('o.status', $statuses));
    }

    private function dimensionColumn(string $dimension): string
    {
        return ['store' => 'f.store_id', 'branch' => 'f.branch_id', 'driver' => 'o.driver_id'][$dimension];
    }

    /** Median of the store's response time, overall or per group: the middle value(s) by row number. */
    private function medianResponse(?string $column = null, array $ids = []): Collection
    {
        $response = $this->durationSql()['response'];
        $partition = $column !== null ? "PARTITION BY {$column} " : '';
        $ranked = $this->orders()->whereRaw("{$response} IS NOT NULL")->when($column !== null, fn (Builder $q) => $q->whereIn($column, $ids))
            ->selectRaw(($column ?? '0')." AS dimension_id, {$response} AS v, ROW_NUMBER() OVER ({$partition}ORDER BY {$response}) AS rn, COUNT(*) OVER ({$partition}) AS c");

        return DB::query()->fromSub($ranked, 't')->whereRaw('rn * 2 BETWEEN c AND c + 2')->groupBy('dimension_id')
            ->selectRaw('dimension_id, AVG(v) AS median')->get()->each(fn (object $row) => $row->median = self::number($row->median));
    }

    /** @return array<string, string> seconds per order, NULL when a needed timestamp is missing */
    private function durationSql(): array
    {
        $d = $this->seconds(...);
        $late = fn (string $from, string $to) => "CASE WHEN {$from} IS NULL OR {$to} IS NULL THEN NULL WHEN {$to} > {$from} THEN {$d($from, $to)} ELSE 0 END";

        return [
            // A scheduled order waits on purpose: its approval and total times say nothing about work.
            'approval' => "CASE WHEN o.type = 'immediate' THEN {$d('o.created_at', 'f.approved_at')} END",
            'admin_after_timeout' => "CASE WHEN f.confirmation_method = '".OrderFulfilment::METHOD_AFTER_TIMEOUT."' THEN {$d('f.timed_out_at', 'f.confirmed_at')} END",
            'response' => $d('f.first_requested_at', 'f.first_response_at'),
            'original_estimate' => 'f.original_prep_minutes * 60',
            'revised_estimate' => "CASE WHEN f.estimate_changes > 0 THEN {$d('f.preparation_started_at', 'f.current_ready_at')} END",
            'actual_preparation' => $d('f.preparation_started_at', 'f.ready_at'),
            'preparation_delay' => $late('f.original_ready_at', 'f.ready_at'),
            'assignment' => $d('f.confirmed_at', 'f.first_assigned_at'),
            'ready_without_driver' => $late('f.ready_at', 'f.first_assigned_at'),
            'travel' => $d('f.store_en_route_at', 'f.store_arrived_at'),
            // Waiting for a driver, or (self-pickup) for the customer: never mixed.
            'ready_waiting' => "CASE WHEN o.fulfillment_method = 'delivery' THEN {$d('f.ready_at', 'f.collected_at')} END",
            'customer_waiting' => "CASE WHEN o.fulfillment_method = 'pickup' THEN {$d('f.ready_at', 'f.collected_at')} END",
            'driver_waiting' => $d('f.store_arrived_at', 'f.collected_at'),
            'total' => "CASE WHEN o.type = 'immediate' THEN {$d('o.created_at', 'f.collected_at')} END",
        ];
    }

    /** @return array<string, array{0: string, 1: string}> [counted when, out of] */
    private function rateSql(): array
    {
        $asked = "f.processing_mode = '".OrderFulfilment::MODE_APP."' AND f.first_requested_at IS NOT NULL";
        $rejection = OrderIssue::KIND_REJECTION;

        return [
            'confirmed_by_store' => ["f.confirmation_method = '".OrderFulfilment::METHOD_STORE."'", $asked],
            'rejected' => ["EXISTS (SELECT 1 FROM order_issues r WHERE r.order_id = o.id AND r.kind = '{$rejection}')", $asked],
            'timed_out' => ['f.timeout_count > 0', $asked],
            'intervention' => ['f.admin_intervention = 1', $asked],
            'on_time_original' => ['f.ready_at <= f.original_ready_at', 'f.ready_at IS NOT NULL AND f.original_ready_at IS NOT NULL'],
            'on_time_revised' => ['f.ready_at <= f.current_ready_at', 'f.ready_at IS NOT NULL AND f.current_ready_at IS NOT NULL'],
            'extended' => ['f.estimate_changes > 0', 'f.confirmed_at IS NOT NULL'],
            'collected_without_ready' => ['f.collected_without_ready = 1', 'f.collected_at IS NOT NULL'],
        ];
    }

    private function seconds(string $from, string $to): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? "(CAST(strftime('%s', {$to}) AS INTEGER) - CAST(strftime('%s', {$from}) AS INTEGER))"
            : "TIMESTAMPDIFF(SECOND, {$from}, {$to})";
    }

    private static function number(mixed $value): ?float
    {
        return $value === null ? null : (float) $value;
    }

    private static function time(?string $utc): ?string
    {
        return $utc === null ? null : AdminTimezone::local(Carbon::parse($utc, 'UTC'))?->format('Y-m-d H:i:s');
    }

    /** A cell starting with a formula character would run in a spreadsheet; names come from people. */
    private static function csvCell(mixed $value): mixed
    {
        return is_string($value) && preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;
    }
}
