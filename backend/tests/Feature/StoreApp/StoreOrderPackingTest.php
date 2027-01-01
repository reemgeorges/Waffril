<?php

namespace Tests\Feature\StoreApp;

use App\Events\Realtime\StoreOrderPacked;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\StoreAccount;
use App\Services\Fulfilment\FulfilmentService;
use App\Support\Broadcasting\RecordingBroadcaster;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use RuntimeException;

/**
 * WAFFRLI (2027-01-04) — packing marks shared by the devices of a
 * restaurant. The races are in FulfilmentConcurrencyTest (real MySQL).
 */
class StoreOrderPackingTest extends StoreAppTestCase
{
    /** 3 × one product, 1 × another product, 2 × a package of three components: five checklist entries. @return array{0: Order, 1: int, 2: int, 3: int} */
    private function checklist(): array
    {
        $order = $this->preparing();
        $first = $order->items()->firstOrFail();
        $second = $first->replicate();
        $second->save();
        $package = $first->replicate();
        $package->save();
        DB::table('order_items')->where('id', $first->id)->update(['quantity' => 3, 'line_subtotal' => DB::raw('unit_price * 3'), 'line_total' => DB::raw('unit_price * 3 - offer_discount_amount')]);
        DB::table('order_items')->where('id', $package->id)->update(['quantity' => 2, 'line_subtotal' => DB::raw('unit_price * 2'), 'line_total' => DB::raw('unit_price * 2 - offer_discount_amount'), 'package_snapshot' => json_encode(['contents' => [
            ['name' => ['en' => 'Burger', 'ar' => 'برغر'], 'quantity' => 2, 'is_free' => false, 'options' => []],
            ['name' => ['en' => 'Cola', 'ar' => 'كولا'], 'quantity' => 4, 'is_free' => true, 'options' => []],
            ['name' => ['en' => 'Fries', 'ar' => 'بطاطا'], 'quantity' => 1, 'options' => []],
        ]])]);

        return [$order->fresh(), $first->id, $second->id, $package->id];
    }

    private function line(int $item, ?int $index = null, mixed $packed = true): array
    {
        return ['item_id' => $item, 'index' => $index, 'packed' => $packed];
    }

    private function pack(Order $order, array $lines, ?StoreAccount $account = null, array $more = [], array $headers = []): TestResponse
    {
        return $this->app($account)->putJson("/api/v1/store/orders/{$order->id}/packed", ['lines' => $lines] + $more, $headers);
    }

    private function details(Order $order, ?StoreAccount $account = null): array
    {
        return $this->app($account)->getJson("/api/v1/store/orders/{$order->id}")->assertOk()->json('data.order');
    }

    /** @return list<array<string, mixed>> */
    private function packedEvents(StoreAccount $account): array
    {
        return array_column(RecordingBroadcaster::on("private-store-account.{$account->id}", 'store.order_packed'), 'payload');
    }

    private function marks(Order $order): array
    {
        return DB::table('order_packed_lines')->where('order_id', $order->id)->orderBy('order_item_id')->orderBy('component_index')->get()->map(fn ($r) => [$r->order_item_id, $r->component_index, $r->packed_by])->all();
    }

    public function test_marks_are_shared_and_any_employee_may_remove_them(): void
    {
        [$order, $first, $second, $package] = $this->checklist();
        $employee = $this->account($this->store, 'employee');
        $this->assertSame(['version' => 0, 'can_edit' => true, 'packed_count' => 0, 'total_count' => 5], $this->details($order)['packing']);

        $data = $this->pack($order, [$this->line($first), $this->line($package, 0), $this->line($package, 2)])->assertOk()->json('data');
        $this->assertSame(['packing', 'lines'], array_keys($data));
        $this->assertSame(['version' => 1, 'can_edit' => true, 'packed_count' => 3, 'total_count' => 5], $data['packing']);
        $this->assertSame([$this->line($first), $this->line($package, 0), $this->line($package, 2)], $data['lines']);

        $seen = $this->details($order, $employee);
        $items = collect($seen['items'])->keyBy('id');
        $this->assertSame([true, false, null], [$items[$first]['packed'], $items[$second]['packed'], $items[$package]['packed']]);
        $this->assertSame([true, false, true], array_column($items[$package]['package_contents'], 'packed'));
        $this->assertSame([3, 2], [$items[$first]['quantity'], $items[$package]['package_contents'][0]['quantity']], 'quantities stay as they were');
        $this->assertSame($data['packing'], $seen['packing']);

        // Another employee removes one mark and sets another in the same request.
        $this->pack($order, [$this->line($first, null, false), $this->line($package, 1)], $employee)->assertOk()->assertJsonPath('data.packing.version', 2)->assertJsonPath('data.packing.packed_count', 3);
        $this->assertSame([[$package, 0, $this->manager->id], [$package, 1, $employee->id], [$package, 2, $this->manager->id]], $this->marks($order));
        // `index` may be left out for a product; null and 0 are different entries.
        $this->pack($order, [['item_id' => $first, 'packed' => true]])->assertOk()->assertJsonPath('data.lines.0.index', null);
    }

    public function test_a_repeated_state_changes_and_announces_nothing(): void
    {
        [$order, $first, , $package] = $this->checklist();
        $employee = $this->account($this->store, 'employee');
        $this->pack($order, [$this->line($first), $this->line($package, 0)])->assertOk();
        $rows = DB::table('order_packed_lines')->get()->all();
        $this->travel(5)->minutes();
        foreach ([[$this->line($first), $this->line($package, 0)], [$this->line($first), $this->line($first)], [$this->line($package, 1, false)]] as $lines) {
            $this->pack($order, $lines, $employee)->assertOk()->assertJsonPath('data.packing.version', 1);
        }
        // A lost answer: the request is sent again with the version it was made from.
        $this->pack($order, [$this->line($first), $this->line($package, 0)], null, ['expected_version' => 0])->assertOk()->assertJsonPath('data.packing.version', 1);
        $this->assertEquals($rows, DB::table('order_packed_lines')->get()->all(), 'who and when stay the first ones');
        $this->assertCount(1, $this->packedEvents($employee));
    }

    public function test_one_wrong_line_refuses_the_whole_request(): void
    {
        [$order, $first, , $package] = $this->checklist();
        $foreign = $this->preparing()->items()->firstOrFail()->id;
        $wrong = [
            'another order' => [$this->line($foreign)], 'unknown item' => [$this->line(999999)], 'index of a product' => [$this->line($first, 0)],
            'component that does not exist' => [$this->line($package, 3)], 'negative' => [$this->line($first, -1)], 'negative component' => [$this->line($package, -1)],
            'package as one line' => [$this->line($package)], 'contradiction' => [$this->line($package, 1), $this->line($package, 1, false)],
        ];
        foreach ($wrong as $case => $lines) {
            $this->pack($order, [$this->line($first), ...$lines])->assertStatus(422)->assertJsonPath('error_code', 'packing_line_invalid')->assertJsonPath('data', null);
            $this->assertSame([], $this->marks($order), $case);
        }
        $malformed = [[], array_fill(0, 101, $this->line($first)), [$this->line($first, null, 'maybe')], [['item_id' => $first]], [['packed' => true]], ['x'], ['a' => $this->line($first)], [$this->line($first, null, null)], [['item_id' => $first, 'index' => 'one', 'packed' => true]]];
        foreach ($malformed as $lines) {
            $this->pack($order, $lines)->assertStatus(400);
        }
        $this->pack($order, [$this->line($first)], null, ['expected_version' => -1])->assertStatus(400);
        $this->app()->putJson("/api/v1/store/orders/{$order->id}/packed", [])->assertStatus(400);
        $this->pack($order, array_fill(0, 100, $this->line($first)))->assertOk();
        $this->assertSame(1, (int) $this->f($order)->packing_version);
    }

    public function test_only_authorized_accounts_of_the_branch(): void
    {
        [$order, $first] = $this->checklist();
        $line = [$this->line($first)];
        $limited = $this->account($this->store, 'employee', [], ['permissions' => ['orders.confirm']]);
        $this->pack($order, $line, $limited)->assertStatus(403)->assertJsonPath('error_code', 'permission_denied');
        $this->assertFalse($this->details($order, $limited)['packing']['can_edit'], 'may look, may not change');

        $elsewhere = $this->branch($this->store, $this->city);
        $this->enableApp($elsewhere);
        $otherStore = $this->store();
        $this->enableApp($this->branch($otherStore, $this->city));
        foreach ([$this->account($this->store, 'manager', [$elsewhere]), $this->account($otherStore)] as $account) {
            // The same answer whether or not the lines would be right.
            foreach ([$line, [$this->line(999999)]] as $lines) {
                $this->pack($order, $lines, $account)->assertStatus(404)->assertJsonPath('error_code', 'order_not_found');
            }
        }
        $inactive = $this->account($this->store);
        $inactive->forceFill(['is_active' => false])->save();
        $this->assertContains($this->pack($order, $line, $inactive)->status(), [401, 403]);
        $this->app['auth']->forgetGuards();
        $this->flushHeaders()->putJson("/api/v1/store/orders/{$order->id}/packed", ['lines' => $line])->assertStatus(401);
        $this->assertSame([], $this->marks($order));
    }

    public function test_only_while_the_store_prepares_the_order(): void
    {
        $waiting = $this->approved();
        $this->pack($waiting, [$this->line($waiting->items()->firstOrFail()->id)])->assertStatus(409)->assertJsonPath('error_code', 'packing_closed');

        [$ready, $first] = $this->checklist();
        $this->pack($ready, [$this->line($first)])->assertOk();
        // Unmarked lines never hold "ready" back.
        $this->app()->postJson("/api/v1/store/orders/{$ready->id}/ready")->assertOk()->assertJsonPath('data.order.packing', ['version' => 1, 'can_edit' => false, 'packed_count' => 1, 'total_count' => 5]);
        // A late change neither reopens the order nor hides behind a version conflict.
        $this->pack($ready, [$this->line($first, null, false)], null, ['expected_version' => 0])->assertStatus(409)->assertJsonPath('error_code', 'packing_closed')->assertJsonPath('data.fulfilment.state', 'ready');
        $this->assertCount(1, $this->marks($ready));

        [$cancelled, $first] = $this->checklist();
        $this->orders()->cancelByAdmin($cancelled, $this->admin, ['reason_code' => 'other']);
        $this->pack($cancelled, [$this->line($first)])->assertStatus(409)->assertJsonPath('error_code', 'packing_closed');

        [$taken, $first] = $this->checklist();
        app(FulfilmentService::class)->takeOver($taken, $this->admin, 'The store does not answer');
        $this->pack($taken, [$this->line($first)], null, ['expected_version' => 9])->assertStatus(409)->assertJsonPath('error_code', 'taken_over');
        $this->assertFalse($this->details($taken)['packing']['can_edit']);
    }

    public function test_an_old_version_never_overwrites_newer_work(): void
    {
        [$order, $first, $second] = $this->checklist();
        $this->pack($order, [$this->line($first)], null, ['expected_version' => 0])->assertOk()->assertJsonPath('data.packing.version', 1);
        $this->pack($order, [$this->line($first, null, false)])->assertOk();
        // Offline since version 1, this device still wants the mark a colleague removed.
        $answer = $this->pack($order, [$this->line($first), $this->line($second)], null, ['expected_version' => 1])->assertStatus(409)->assertJsonPath('error_code', 'packing_version_conflict');
        $this->assertSame(['version' => 2, 'can_edit' => true, 'packed_count' => 0, 'total_count' => 5], $answer->json('data.packing'));
        $this->assertSame([$this->line($first, null, false), $this->line($second, null, false)], $answer->json('data.lines'));
        $this->assertSame($order->id, $answer->json('data.order_id'));
        $this->assertSame([], $this->marks($order));
        $this->pack($order, [$this->line($second)], null, ['expected_version' => 2])->assertOk()->assertJsonPath('data.packing.version', 3);
        $this->pack($order, [$this->line($first)])->assertOk()->assertJsonPath('data.packing.version', 4);
    }

    public function test_every_authorized_device_hears_the_change_and_nobody_else(): void
    {
        [$order, $first, , $package] = $this->checklist();
        $employee = $this->account($this->store, 'employee', [$this->branch]);
        $elsewhere = $this->branch($this->store, $this->city);
        $this->enableApp($elsewhere);
        $outsiders = [$this->account($this->store, 'manager', [$elsewhere]), $this->account($this->store(), 'manager'), $this->account($this->store, 'manager', [], ['is_active' => false])];
        $this->pack($order, [$this->line($first)])->assertOk();
        RecordingBroadcaster::reset();
        Notification::fake();
        $timeline = DB::table('order_fulfilment_events')->count();

        $this->pack($order, [$this->line($first), $this->line($package, 1)])->assertOk();
        $expected = ['order_id' => $order->id, 'branch_id' => $this->branch->id, 'version' => 2, 'lines' => [$this->line($package, 1)], 'server_time' => now()->toIso8601String()];
        $this->assertSame([$expected], $this->packedEvents($this->manager), 'the changed line only');
        $this->assertSame([$expected], $this->packedEvents($employee));
        foreach ($outsiders as $account) {
            $this->assertSame([], $this->packedEvents($account));
        }
        $this->assertCount(1, RecordingBroadcaster::$sent, 'no other live event: no order change, no administration refresh');
        Notification::assertNothingSent();
        $this->assertSame($timeline, DB::table('order_fulfilment_events')->count());
    }

    public function test_the_sending_connection_is_left_out(): void
    {
        [$order, $first] = $this->checklist();
        $socket = function (array $headers, bool $packed) use ($order, $first): ?string {
            Queue::fake();
            $this->pack($order, [$this->line($first, null, $packed)], null, [], $headers)->assertOk();
            $jobs = Queue::pushed(BroadcastEvent::class, fn ($job) => $job->event instanceof StoreOrderPacked);
            $this->assertCount(1, $jobs);
            $this->flushHeaders();

            return $jobs->first()->event->socket;
        };
        $this->assertSame('1234.5678', $socket(['X-Socket-ID' => '1234.5678'], true));
        $this->assertNull($socket([], false));
        $this->assertNull($socket(['X-Socket-ID' => 'not-a-socket'], true), 'a malformed id must not cost the others the event');
    }

    public function test_nothing_is_announced_when_the_change_is_rolled_back(): void
    {
        [$order, $first] = $this->checklist();
        RecordingBroadcaster::reset();
        try {
            DB::transaction(function () use ($order, $first) {
                app(FulfilmentService::class)->setPackedByStore($this->manager, $order->id, [$this->line($first)]);
                throw new RuntimeException('later failure');
            });
        } catch (RuntimeException) {
        }
        $this->assertSame([[], 0], [$this->marks($order), (int) $this->f($order)->packing_version]);
        $this->assertSame([], $this->packedEvents($this->manager));
    }

    public function test_the_order_itself_does_not_change(): void
    {
        [$order, $first, $second, $package] = $this->checklist();
        $state = fn () => [
            (array) DB::table('orders')->find($order->id), collect((array) DB::table('order_fulfilments')->where('order_id', $order->id)->first())->except('packing_version')->all(),
            DB::table('order_payments')->where('order_id', $order->id)->get()->all(), DB::table('order_items')->where('order_id', $order->id)->get()->all(),
            DB::table('order_status_histories')->count(), DB::table('notifications')->count(), DB::table('operational_alerts')->count(),
        ];
        $before = $state();
        $this->travel(2)->minutes();
        $this->pack($order, [$this->line($first), $this->line($second), $this->line($package, 0), $this->line($package, 1), $this->line($package, 2)])->assertOk()->assertJsonPath('data.packing.packed_count', 5);
        $this->pack($order, [$this->line($first, null, false)])->assertOk();
        $this->assertEquals($before, $state());
        // An old application goes on as before.
        $this->app()->postJson("/api/v1/store/orders/{$order->id}/ready")->assertOk()->assertJsonPath('data.order.fulfilment.state', 'ready');
        $this->assertSame((int) $before[1]['revision'] + 1, (int) $this->f($order)->revision);
    }

    public function test_lists_stay_as_they_were(): void
    {
        [$order] = $this->checklist();
        foreach (['/api/v1/store/orders' => 'data.orders.0', '/api/v1/store/orders?status=all' => 'data.orders.0'] as $url => $path) {
            $row = $this->app()->getJson($url)->assertOk()->json($path);
            $this->assertSame($order->id, $row['id']);
            $this->assertArrayNotHasKey('packing', $row);
        }
    }

    public function test_queries_do_not_grow_with_the_lines(): void
    {
        [$order, $first, , $package] = $this->checklist();
        $cost = function (callable $run): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $run();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $token = $this->manager->createToken('perf', ['store'])->plainTextToken;
        $url = "/api/v1/store/orders/{$order->id}";
        $this->api($token)->getJson($url)->assertOk();
        $read = fn () => $this->api($token)->getJson($url)->assertOk();
        $write = fn (array $lines) => fn () => $this->api($token)->putJson($url.'/packed', ['lines' => $lines])->assertOk();
        $readSmall = $cost($read);
        $writeSmall = $cost($write([$this->line($first)]));
        $lines = [];
        foreach (range(1, 15) as $i) {
            $product = OrderItem::query()->findOrFail($first)->replicate();
            $product->save();
            $bundle = OrderItem::query()->findOrFail($package)->replicate();
            $bundle->save();
            array_push($lines, $this->line($product->id), ...array_map(fn ($c) => $this->line($bundle->id, $c), [0, 1, 2]));
        }
        $writeLarge = $cost($write($lines));
        $this->assertCount(61, $this->marks($order));
        $this->assertSame([$readSmall, $writeSmall], [$cost($read), $writeLarge], '1 line and 60 lines cost the same');
        fwrite(STDERR, getenv('WAFFRLI_SHOW_COST') ? "details {$readSmall} queries, change {$writeSmall} queries\n" : '');
    }
}
