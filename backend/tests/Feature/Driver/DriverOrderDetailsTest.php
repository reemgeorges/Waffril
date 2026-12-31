<?php

namespace Tests\Feature\Driver;

use App\Events\Realtime\DeliveryOfferChanged;
use App\Http\Resources\Model\Driver\DriverOfferResource;
use App\Models\DeliveryOffer;
use App\Models\Driver;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\StorePackage;
use Database\Seeders\Demo\DemoPeopleSeeder;
use Database\Seeders\WaffrliDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * WAFFRLI (2026-12-31) — what the driver app additionally reads: the store's
 * picture, item pictures, free package items, the delivery charge (apart
 * from the driver's earnings) and the translated vehicle type.
 */
class DriverOrderDetailsTest extends TestCase
{
    use RefreshDatabase;

    private Driver $driver;

    private Order $order;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');
        $this->seed(WaffrliDemoSeeder::class);
        $this->driver = DemoPeopleSeeder::driver(1);
        $this->token = $this->driver->createToken('t', ['driver', '*'])->plainTextToken;
        $this->order = Order::query()->where('driver_id', $this->driver->id)->where('status', 'assigned')->firstOrFail();
    }

    private function read(string $path, string $locale = 'en'): array
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$this->token, 'Accept-Language' => $locale])->getJson('/api/v1/driver/'.$path)->assertOk()->json('data');
    }

    private function picture(string $path): string
    {
        return Storage::disk('public')->url($path);
    }

    /** Turns one line of the order into a package line with an included and a free item. */
    private function packageLine(OrderItem $item): StorePackage
    {
        $package = StorePackage::query()->create(['store_id' => $this->order->branch->store_id, 'name' => ['ar' => 'باقة', 'en' => 'Package'], 'price_amount' => '10', 'price_currency' => 'USD', 'is_active' => true]);
        DB::table('store_packages')->where('id', $package->id)->update(['image' => 'packages/p.webp', 'image_thumb' => 'packages/thumbs/p.webp']);
        DB::table('order_items')->where('id', $item->id)->update([
            'store_package_id' => $package->id, 'quantity' => 2,
            'package_snapshot' => json_encode(['contents' => [
                ['product_id' => 1, 'name' => ['ar' => 'برغر', 'en' => 'Burger'], 'quantity' => 1, 'is_free' => false, 'options' => []],
                ['product_id' => 2, 'name' => ['ar' => 'كولا', 'en' => 'Cola'], 'quantity' => 2, 'is_free' => true, 'options' => []],
                ['product_id' => 3, 'name' => ['ar' => 'صلصة', 'en' => 'Sauce'], 'quantity' => 1],
            ]]),
        ]);

        return $package;
    }

    public function test_the_order_carries_the_stores_and_the_items_pictures(): void
    {
        $item = $this->order->items()->firstOrFail();
        DB::table('stores')->where('id', $this->order->branch->store_id)->update(['logo' => null, 'logo_thumb' => null]);
        DB::table('products')->update(['image' => null, 'image_thumb' => null]);
        $order = $this->read('orders/'.$this->order->id)['order'];
        $this->assertSame(['id', 'name', 'logo_url', 'logo_thumb_url'], array_keys($order['store']));
        $this->assertNull($order['store']['logo_url']);
        $this->assertNull($order['store']['logo_thumb_url']);
        $this->assertNull($order['items'][0]['image_url']);
        $this->assertNull($order['items'][0]['image_thumb_url']);
        $this->assertNull($order['items'][0]['package_contents']);

        DB::table('stores')->where('id', $this->order->branch->store_id)->update(['logo' => 'stores/a.webp', 'logo_thumb' => 'stores/thumbs/a.webp']);
        DB::table('products')->where('id', $item->product_id)->update(['image' => 'products/a.webp', 'image_thumb' => 'products/thumbs/a.webp']);
        Product::query()->whereKey($item->product_id)->firstOrFail()->delete(); // removed from the menu later: still recognisable
        foreach ([$this->read('orders/'.$this->order->id)['order'], collect($this->read('orders/active')['orders'])->firstWhere('id', $this->order->id)] as $order) {
            $this->assertSame($this->picture('stores/a.webp'), $order['store']['logo_url']);
            $this->assertSame($this->picture('stores/thumbs/a.webp'), $order['store']['logo_thumb_url']);
            $this->assertSame($this->picture('products/a.webp'), $order['items'][0]['image_url']);
            $this->assertSame($this->picture('products/thumbs/a.webp'), $order['items'][0]['image_thumb_url']);
        }
    }

    public function test_free_items_of_a_package_are_marked(): void
    {
        $this->packageLine($this->order->items()->firstOrFail());
        $line = $this->read('orders/'.$this->order->id)['order']['items'][0];
        $this->assertSame([['Burger', 2, false], ['Cola', 4, true], ['Sauce', 2, false]], array_map(fn ($c) => [$c['name'], $c['quantity'], $c['is_free']], $line['package_contents']));
        $this->assertSame($this->picture('packages/p.webp'), $line['image_url']);
        $this->assertSame($this->picture('packages/thumbs/p.webp'), $line['image_thumb_url']);
    }

    public function test_the_delivery_charge_is_shown_apart_from_the_drivers_earnings(): void
    {
        $before = $this->read('orders/'.$this->order->id)['order']['payment'];
        $customer = $this->order->user;
        $token = $customer->createToken('t', ['user', '*'])->plainTextToken;
        $this->app['auth']->forgetGuards();
        $amounts = $this->withHeaders(['Authorization' => 'Bearer '.$token])->getJson('/api/v1/customer/orders/'.$this->order->id)->assertOk()->json('data.order.amounts');
        $this->assertSame($amounts['delivery_fee'], $before['delivery_fee'], 'The same charge the customer sees.');
        $this->assertSame($amounts['total'], $before['order_total']);
        $this->assertSame([], array_filter(array_keys($before), fn ($key) => str_contains($key, 'earn')));

        $free = Order::query()->where('free_delivery_applied', true)->whereNotNull('driver_id')->firstOrFail();
        $this->token = $free->driver->createToken('t', ['driver', '*'])->plainTextToken;
        $path = in_array($free->status->value, ['delivered', 'cancelled'], true) ? 'orders/history?per_page=50' : 'orders/active';
        $payment = collect($this->read($path)['orders'])->firstWhere('id', $free->id)['payment'];
        $this->assertSame(0.0, (float) $payment['delivery_fee']);
    }

    public function test_an_offer_carries_the_picture_and_the_charge_but_no_items(): void
    {
        DB::table('stores')->where('id', $this->order->branch->store_id)->update(['logo' => 'stores/a.webp', 'logo_thumb' => null]);
        $offer = new DeliveryOffer;
        $offer->forceFill(['status' => 'pending', 'driver_id' => $this->driver->id, 'order_id' => $this->order->id, 'offered_at' => now(), 'expires_at' => now()->addMinute()]);
        $data = json_decode(DriverOfferResource::make($offer->load(DriverOfferResource::WITH))->toJson(), true);
        $this->assertSame($this->picture('stores/a.webp'), $data['store']['logo_url']);
        $this->assertNull($data['store']['logo_thumb_url']);
        $this->assertSame($this->read('orders/'.$this->order->id)['order']['payment']['delivery_fee'], $data['payment']['delivery_fee']);
        $this->assertArrayNotHasKey('items', $data);
    }

    public function test_the_live_offer_is_the_same_as_the_offer_read_over_http(): void
    {
        DB::table('stores')->where('id', $this->order->branch->store_id)->update(['logo' => 'stores/a.webp', 'logo_thumb' => 'stores/thumbs/a.webp']);
        $offer = new DeliveryOffer;
        $offer->forceFill(['status' => 'pending', 'driver_id' => $this->driver->id, 'order_id' => $this->order->id, 'offered_at' => now(), 'expires_at' => now()->addMinutes(5), 'round' => 1, 'attempt' => 1, 'source' => 'auto'])->save();
        $live = json_decode((string) json_encode((new DeliveryOfferChanged('offer.created', $offer->id, $this->driver->id, $this->order->id, 'pending', null, now()->toIso8601String()))->broadcastWith()), true)['offer'];
        $read = $this->read('offers/current', $this->driver->language ?? 'ar')['offer'];
        foreach ([$live, $read] as $data) {
            $this->assertSame([$this->picture('stores/a.webp'), $this->picture('stores/thumbs/a.webp')], [$data['store']['logo_url'], $data['store']['logo_thumb_url']]);
        }
        $this->assertSame($read['payment'], $live['payment']);
        $this->assertArrayHasKey('delivery_fee', $live['payment']);
        $this->assertSame([$read['order']['items_count'], $read['order']['lines_count']], [$live['order']['items_count'], $live['order']['lines_count']]);
    }

    public function test_an_order_still_names_a_store_that_left_the_catalog(): void
    {
        DB::table('stores')->where('id', $this->order->branch->store_id)->update(['logo' => 'stores/a.webp', 'deleted_at' => now()]);
        DB::table('branches')->where('id', $this->order->branch_id)->update(['deleted_at' => now()]);
        $expected = [$this->order->branch->store_id, $this->picture('stores/a.webp')];
        $store = $this->read('orders/'.$this->order->id)['order']['store'];
        $this->assertSame($expected, [$store['id'], $store['logo_url']]);
        $this->assertNotNull($store['name']);

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer '.$this->order->user->createToken('t', ['user', '*'])->plainTextToken]);
        foreach (['orders/'.$this->order->id => 'data.order', 'orders?per_page=50' => 'data.orders'] as $path => $key) {
            $data = $this->getJson('/api/v1/customer/'.$path)->assertOk()->json($key);
            $order = array_is_list($data) ? collect($data)->firstWhere('id', $this->order->id) : $data;
            $this->assertSame($expected, [$order['branch']['store']['id'], $order['branch']['store']['logo_url']]);
        }
    }

    public function test_the_vehicle_type_is_translated_when_it_is_a_known_word(): void
    {
        $cases = ['motorcycle' => ['دراجة نارية', 'Motorcycle'], ' Car ' => ['سيارة', 'Car'], 'Honda 125.5' => ['Honda 125.5', 'Honda 125.5'], 'موتور' => ['موتور', 'موتور'], 'unknown' => ['unknown', 'unknown']];
        foreach ($cases as $typed => [$ar, $en]) {
            DB::table('drivers')->where('id', $this->driver->id)->update(['vehicle_type' => $typed]);
            $this->assertSame(['type' => $typed, 'type_label' => $ar, 'plate' => $this->driver->vehicle_plate], $this->read('me', 'ar')['driver']['vehicle']);
            $this->assertSame($en, $this->read('me')['driver']['vehicle']['type_label']);
        }
        DB::table('drivers')->where('id', $this->driver->id)->update(['vehicle_type' => null]);
        $this->assertNull($this->read('me')['driver']['vehicle']['type_label']);
    }

    public function test_pictures_do_not_add_a_query_per_item(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->read('orders/'.$this->order->id);

            return count(DB::getQueryLog());
        };
        $count();
        $one = $count();
        $item = $this->order->items()->firstOrFail();
        foreach (range(1, 6) as $i) {
            $copy = $item->replicate();
            $copy->product_id = Product::query()->where('store_id', $this->order->branch->store_id)->inRandomOrder()->value('id');
            $copy->save();
        }
        $this->assertSame($one, $count());
    }
}
