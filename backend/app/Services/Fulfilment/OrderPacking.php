<?php

namespace App\Services\Fulfilment;

use App\Enums\FulfilmentState;
use App\Exceptions\BusinessRuleException;
use App\Models\Order;
use App\Models\OrderFulfilment;
use App\Models\OrderItem;
use App\Models\StoreAccount;
use App\Support\StoreApp\StorePermissions;
use Illuminate\Support\Facades\DB;

/**
 * WAFFRLI (2027-01-04) — the packing checklist shared by a restaurant's
 * devices: which lines of an order are already in the bag.
 *
 * A checklist entry is an ordinary product line (index null) or one component
 * of a package line (its position in the order's own snapshot). Quantities
 * never add entries. The marks are a help for the employees, nothing more:
 * no status, `revision`, time, amount, notification or timeline entry depends
 * on them, and "ready" never requires them.
 */
final class OrderPacking
{
    /** The API's null index as stored (see the migration). */
    private const PRODUCT = -1;

    /**
     * Brings the given lines to the requested state. Called by FulfilmentService inside the
     * transaction that holds the locks of the order and of its fulfilment.
     *
     * @param  list<array{item_id: int|string, index?: int|string|null, packed: mixed}>  $lines
     * @return array{packing: array<string, mixed>, lines: list<array{item_id: int, index: ?int, packed: bool}>}
     */
    public function apply(Order $order, OrderFulfilment $f, StoreAccount $account, array $lines, ?int $expectedVersion): array
    {
        $entries = self::entries($order);
        $wanted = $this->wanted($entries, $lines);
        $rows = DB::table('order_packed_lines')->where('order_id', $order->id)->get(['id', 'order_item_id', 'component_index'])
            ->mapWithKeys(fn ($row) => [self::key((int) $row->order_item_id, (int) $row->component_index) => (int) $row->id])->all();
        $changed = array_filter($wanted, fn (bool $packed, string $key) => $packed !== isset($rows[$key]), ARRAY_FILTER_USE_BOTH);

        // An unchanged result is a success whatever the caller had seen: a repeated request after a lost answer.
        if ($changed !== [] && $expectedVersion !== null && $expectedVersion !== $f->packing_version) {
            throw new BusinessRuleException(__('fulfilment.errors.packing_version_conflict'), 409, errorCode: 'packing_version_conflict', current: FulfilmentPresenter::conflict($order, $f) + [
                'packing' => $this->summary($f, $account, count($entries), count(array_intersect_key($rows, $entries)), $f->packing_version),
                'lines' => self::lines($entries, array_map(fn (string $key) => isset($rows[$key]), array_combine(array_keys($wanted), array_keys($wanted)))),
            ]);
        }

        if ($changed !== []) {
            $add = array_keys(array_filter($changed));
            $remove = array_diff_key($changed, array_flip($add));
            if ($add !== []) {
                $now = now();
                DB::table('order_packed_lines')->insert(array_map(fn (string $key) => [
                    'order_id' => $order->id, 'order_item_id' => $entries[$key][0], 'component_index' => $entries[$key][1] ?? self::PRODUCT,
                    'packed_by' => $account->id, 'packed_at' => $now,
                ], $add));
            }
            if ($remove !== []) {
                DB::table('order_packed_lines')->whereIn('id', array_values(array_intersect_key($rows, $remove)))->delete();
            }
            // Not a model save: nothing else of the fulfilment changes, not even its updated_at.
            DB::table('order_fulfilments')->where('id', $f->id)->increment('packing_version');
            $f->packing_version++;
            $f->syncOriginalAttribute('packing_version');
            $rows = array_diff_key($rows, $remove) + array_flip($add);
            StoreNotifier::packed($order, $f, self::lines($entries, $changed));
        }

        return [
            'packing' => $this->summary($f, $account, count($entries), count(array_intersect_key($rows, $entries)), $f->packing_version),
            'lines' => self::lines($entries, $wanted),
        ];
    }

    /**
     * The checklist for the order details. Version and marks come from ONE statement, so a change
     * committed meanwhile is either in both or in neither.
     *
     * @return array{packing: array<string, mixed>, packed: array<string, true>} marks by key(item id, index)
     */
    public function read(Order $order, StoreAccount $account): array
    {
        $f = $order->fulfilment;
        $rows = DB::table('order_fulfilments as f')->leftJoin('order_packed_lines as p', 'p.order_id', '=', 'f.order_id')
            ->where('f.order_id', $order->id)->get(['f.packing_version', 'p.order_item_id', 'p.component_index']);
        $packed = $rows->whereNotNull('order_item_id')->mapWithKeys(fn ($row) => [self::key((int) $row->order_item_id, (int) $row->component_index) => true])->all();
        $entries = self::entries($order);

        return [
            'packing' => $this->summary($f, $account, count($entries), count(array_intersect_key($packed, $entries)), (int) $rows->first()?->packing_version),
            'packed' => $packed,
        ];
    }

    public static function key(int $itemId, ?int $index): string
    {
        return $itemId.':'.($index ?? self::PRODUCT);
    }

    /** @return array<string, array{0: int, 1: ?int}> every checklist entry of the order, from its own snapshot */
    private static function entries(Order $order): array
    {
        $entries = [];
        foreach ($order->items as $item) {
            /** @var OrderItem $item */
            $indexes = $item->isPackage() ? array_keys(array_values($item->package_snapshot['contents'] ?? [])) : [null];
            foreach ($indexes as $index) {
                $entries[self::key((int) $item->id, $index)] = [(int) $item->id, $index];
            }
        }

        return $entries;
    }

    /**
     * @param  array<string, array{0: int, 1: ?int}>  $entries
     * @return array<string, bool> the requested state by key; one wrong line refuses the whole request
     */
    private function wanted(array $entries, array $lines): array
    {
        $wanted = [];
        foreach ($lines as $line) {
            $index = isset($line['index']) ? (int) $line['index'] : null;
            $key = self::key((int) $line['item_id'], $index);
            $packed = filter_var($line['packed'], FILTER_VALIDATE_BOOLEAN);
            // A negative index would otherwise look like the stored product marker.
            if (($index !== null && $index < 0) || ! isset($entries[$key]) || ($wanted[$key] ?? $packed) !== $packed) {
                throw new BusinessRuleException(__('fulfilment.errors.packing_line_invalid'), 422, errorCode: 'packing_line_invalid');
            }
            $wanted[$key] = $packed;
        }

        return $wanted;
    }

    /** @return array{version: int, can_edit: bool, packed_count: int, total_count: int} */
    private function summary(OrderFulfilment $f, StoreAccount $account, int $total, int $packed, int $version): array
    {
        return [
            'version' => $version,
            'can_edit' => $f->isStoreManaged() && $f->state === FulfilmentState::Preparing && $account->mayDo(StorePermissions::ORDERS_READY),
            'packed_count' => $packed,
            'total_count' => $total,
        ];
    }

    /**
     * @param  array<string, array{0: int, 1: ?int}>  $entries
     * @param  array<string, bool>  $state
     * @return list<array{item_id: int, index: ?int, packed: bool}>
     */
    private static function lines(array $entries, array $state): array
    {
        return array_map(fn (string $key, bool $packed) => ['item_id' => $entries[$key][0], 'index' => $entries[$key][1], 'packed' => $packed], array_keys($state), array_values($state));
    }
}
