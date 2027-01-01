<?php

namespace Tests\Feature\Localization;

use App\Enums\OrderStatus;
use App\Models\Driver;
use App\Models\Order;
use App\Models\User;
use App\Notifications\CustomerOrderUpdate;
use App\Notifications\DriverOrderUpdate;
use Illuminate\Support\Arr;
use Tests\Feature\Customer\CustomerTestCase;

/**
 * 2027-01-05 — what customers, drivers and stores READ in a notification
 * never contains the order number; the payload still carries the order id and
 * its reference, so a tap opens the right order.
 */
class NotificationBodiesWithoutOrderNumberTest extends CustomerTestCase
{
    /** @return array<string, string> */
    private function bodies(): array
    {
        $cases = [];
        foreach (['ar', 'en'] as $language) {
            $root = dirname(__DIR__, 3).'/lang/'.$language;
            $notifications = Arr::dot(Arr::only(require $root.'/notifications.php', ['customer', 'driver']));
            $fulfilment = Arr::dot((require $root.'/fulfilment.php')['notifications']);
            foreach (['notifications' => $notifications, 'fulfilment.notifications' => $fulfilment] as $file => $lines) {
                foreach ($lines as $key => $text) {
                    // Titles keep the reference (unchanged).
                    if (is_string($text) && ! str_ends_with($key, 'title')) {
                        $cases["{$language}: {$file}.{$key}"] = $text;
                    }
                }
            }
        }

        return $cases;
    }

    /** One test for all texts: each test of this class seeds the whole demo database first. */
    public function test_no_body_text_asks_for_the_number(): void
    {
        $bodies = $this->bodies();
        $this->assertGreaterThan(85, count($bodies), 'The scan must find the texts.');
        foreach ($bodies as $name => $text) {
            $this->assertDoesNotMatchRegularExpression('/:(number|order|reference)\b/i', $text, $name);
        }
    }

    public function test_rendered_notifications_name_the_store_and_keep_the_references(): void
    {
        $order = Order::query()->whereNotNull('driver_id')->where('status', OrderStatus::Assigned->value)->firstOrFail();
        $order->forceFill(['order_number' => 'WF000125'])->save();
        $customer = User::query()->findOrFail($order->user_id);
        $driver = Driver::query()->findOrFail($order->driver_id);
        $store = $order->branch->storeOfRecord;

        $sent = [];
        foreach (['accepted', 'assigned', 'picked_up', 'driver_arrived', 'delivered', 'cancelled', 'cancellation_rejected', 'refunded'] as $kind) {
            $sent[] = [new CustomerOrderUpdate($kind, $order), $customer];
        }
        foreach (['assigned', 'unassigned', 'cancelled'] as $event) {
            $sent[] = [new DriverOrderUpdate($event, $order), $driver];
        }
        foreach ($sent as [$notification, $to]) {
            $data = $notification->toArray($to);
            $message = $data['message'];
            foreach (['ar', 'en'] as $language) {
                $this->assertNotSame('', trim($message[$language]));
                $this->assertStringNotContainsString('WF000125', $message[$language]);
                $this->assertStringNotContainsString(':store', $message[$language]);
                if ($to instanceof Driver) {
                    $this->assertStringContainsString($store->getTranslation('name', $language), $message[$language]);
                }
            }
            $this->assertEquals($order->id, $data['order_id']);
            $this->assertSame('WF000125', $data['order_number']);
        }
    }
}
