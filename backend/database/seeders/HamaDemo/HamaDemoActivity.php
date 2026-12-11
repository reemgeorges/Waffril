<?php

namespace Database\Seeders\HamaDemo;

use App\Enums\OrderStatus;
use App\Models\BranchProduct;
use App\Models\BranchProductOption;
use App\Models\Driver;
use App\Models\DriverCashSettlement;
use App\Models\HomeSlider;
use App\Models\Offer;
use App\Models\Order;
use App\Models\OrderCancellationRequest;
use App\Models\OrderPayment;
use App\Models\OrderRating;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Models\UserAddress;
use App\Services\Currency\OperationalMoney;
use App\Services\Customer\CustomerAccountService;
use App\Services\Delivery\DeliveryOfferService;
use App\Services\Driver\DriverCashSettlementService;
use App\Services\Order\OrderAdminService;
use App\Services\Order\RefundService;
use App\Services\Ratings\OrderDriverRatingService;
use App\Services\Ratings\RatingModerationService;
use App\Support\Demo\DemoData;
use App\Support\Money\Denomination;
use App\Support\Money\Money;
use App\Support\Settings\PlatformSettings;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Database\Seeders\Demo\DemoOrderBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * WAFFRLI (2026-12-06) — Hama demo activity: offers and banners, 200 demo
 * orders through the REAL checkout and order services (every status, with
 * cancellations and their reasons, refunds, PLUS free deliveries), cash
 * settlements, ratings (some hidden by moderation), favorites, stored
 * notifications and the final driver states. See HamaDemoSeeder.
 */
class HamaDemoActivity
{
    public const ORDERS = 200;

    /** Order kinds, in a fixed rotation (200 orders). */
    public const PLAN = [
        'delivered' => 118, 'delivered_refund' => 6, 'delivered_request_rejected' => 4,
        'cancel_customer' => 10, 'cancel_admin' => 14, 'cancel_request_approved' => 6, 'cancel_after_pickup' => 4,
        'pending' => 8, 'pending_request' => 4, 'scheduled' => 5, 'accepted' => 10, 'assigned' => 6, 'picked_up' => 5,
    ];

    protected const COMMENTS = [
        5 => ['طلب ممتاز ووصل ساخناً. (تقييم تجريبي)', 'Great order, arrived hot. (demo rating)'],
        4 => ['جيد جداً، تأخر قليلاً. (تقييم تجريبي)', 'Very good, a little late. (demo rating)'],
        3 => ['مقبول. (تقييم تجريبي)', 'OK. (demo rating)'],
        2 => ['نقص في الطلب. (تقييم تجريبي)', 'Something was missing. (demo rating)'],
        1 => ['[تجريبي] تعليق مسيء مخفي من الإشراف', '[demo] Abusive comment hidden by moderation'],
    ];

    public function __construct(protected HamaDemoSeeder $seeder) {}

    /* ------------------------------------------------------ offers, banners */

    /** Product offers on demo products only (active and expired), and demo home banners. */
    public function offersAndBanners(): void
    {
        $anchor = $this->seeder->context->anchor();
        $admin = $this->seeder->context->operator();
        foreach ($this->seeder->orderStores() as $i => $store) {
            $products = $this->demoBranchProducts($store)->take(3)->values();
            foreach ([[0, 'active'], [1, $i % 3 === 0 ? 'expired' : null], [2, $i % 4 === 1 ? 'fixed' : null]] as [$index, $kind]) {
                if ($kind === null || ! isset($products[$index])) {
                    continue;
                }
                $product = $products[$index]->product;
                $percent = (string) (10 + ($i % 3) * 5);
                $this->seeder->registry->created("offer:{$store->slug}:{$kind}", fn () => Offer::create([
                    'store_id' => $store->id, 'branch_id' => null, 'product_id' => $product->id,
                    'name' => $kind === 'expired'
                        ? ['ar' => "عرض تجريبي منتهي: {$product->getTranslation('name', 'ar')}", 'en' => "Expired demo offer: {$product->getTranslation('name', 'en')}"]
                        : ['ar' => "عرض تجريبي: {$product->getTranslation('name', 'ar')}", 'en' => "Demo offer: {$product->getTranslation('name', 'en')}"],
                    'discount_type' => $kind === 'fixed' ? 'fixed' : 'percent',
                    'discount_value' => $kind === 'fixed' ? $this->seeder->base('25', 'offer') : $percent,
                    'starts_at' => $kind === 'expired' ? $anchor->copy()->subDays(35) : $anchor->copy()->subDays(20),
                    'ends_at' => $kind === 'expired' ? $anchor->copy()->subDays(12) : $anchor->copy()->addDays(25),
                    'is_active' => true, 'created_by_admin_id' => $admin->id,
                ]));
            }
        }

        $stores = $this->seeder->orderStores();
        $banners = [
            [1, 'c:hama-sweets-bakeries', ['ar' => 'حلويات حماة (عرض تجريبي)', 'en' => 'Hama sweets (demo banner)'], ['ar' => 'خصومات تجريبية على الحلويات', 'en' => 'Demo discounts on sweets'], 'hama-sweets-bakeries', true],
            [2, 'c:hama-grills', ['ar' => 'مشاوي على الفحم (عرض تجريبي)', 'en' => 'Charcoal grills (demo banner)'], ['ar' => 'اطلب من المطاعم التجريبية', 'en' => 'Order from the demo menus'], 'hama-grills', true],
            [3, 'c:hama-cafes-juices', ['ar' => 'عصائر طازجة (عرض تجريبي)', 'en' => 'Fresh juices (demo banner)'], ['ar' => 'توصيل مجاني لأعضاء بلس التجريبيين', 'en' => 'Free delivery for demo PLUS members'], 'hama-cafes-juices', true],
            [4, 'c:hama-supermarkets', ['ar' => 'عرض منتهٍ (تجريبي)', 'en' => 'Ended offer (demo banner)'], ['ar' => 'لا يظهر بعد انتهاء المدة', 'en' => 'Not shown after its end date'], 'hama-supermarkets', false],
        ];
        foreach ($banners as [$n, $image, $title, $subtitle, $category, $current]) {
            $store = $stores->first(fn (Store $s) => $this->seeder->categoryOf($s) === $category);
            $this->seeder->registry->created("banner:{$n}", fn () => HomeSlider::create([
                'code' => "demo-hama-{$n}", 'title' => $title, 'subtitle' => $subtitle,
                'image' => $this->seeder->image($image), 'store_id' => $store?->id, 'is_active' => true, 'sort_order' => 900 + $n,
                'starts_at' => $anchor->copy()->subDays($current ? 10 : 40), 'ends_at' => $anchor->copy()->addDays($current ? 30 : -15),
            ]));
        }
    }

    /** The store's available demo branch products, in a stable order. @return Collection<int, BranchProduct> */
    public function demoBranchProducts(Store $store): Collection
    {
        $branch = $store->branches->first();

        return BranchProduct::query()->where('branch_id', $branch->id)->where('is_available', true)
            ->whereIn('product_id', DB::table('demo_records')->where('model_type', (new Product)->getMorphClass())
                ->where('demo_key', 'like', "product:{$store->slug}:%")->select('model_id'))
            ->with('product')->orderBy('id')->get();
    }

    /* --------------------------------------------------------------- orders */

    /** The 200 scenarios: [n, kind, customer, store, submitted at, free delivery]. @return list<array> */
    public function scenarios(): array
    {
        $kinds = [];
        foreach (self::PLAN as $kind => $count) {
            $kinds = array_merge($kinds, array_fill(0, $count, $kind));
        }
        // Interleave kinds deterministically so every day has a mix.
        $rotation = [];
        foreach ($kinds as $i => $kind) {
            $rotation[] = [$i, $kind];
        }
        usort($rotation, fn ($a, $b) => (crc32('k|'.$a[0]) <=> crc32('k|'.$b[0])));

        $stores = $this->seeder->orderStores();
        $anchor = $this->seeder->context->anchor();
        $active = ['pending', 'pending_request', 'accepted', 'assigned', 'picked_up', 'scheduled'];
        $scenarios = [];
        foreach ($rotation as $i => [, $kind]) {
            $n = $i + 1;
            $customer = 1 + ($n * 13) % 45;
            $store = $stores[($n * 7) % $stores->count()];
            $free = false;
            if (in_array($kind, $active, true)) {
                $at = $anchor->copy()->subMinutes(5 + ($n % 90));
            } else {
                $day = 1 + ($n * 7) % 29;
                $at = $anchor->copy()->setTimezone(PlatformSettings::timezone())->subDays($day)
                    ->setTime(10 + ($n % 12), ($n * 11) % 60)->setTimezone(config('app.timezone'));
            }
            $scenarios[] = [$n, $kind, $customer, $store, $at, $free];
        }

        // PLUS free deliveries (see HamaDemoPlusContent): member 1 uses both
        // of its 2 (exhausted), member 2 one of 4 (partial), member 3 one.
        // These four slots become delivered orders at the PLUS store.
        foreach ([[1, 1], [2, 1], [3, 2], [4, 3]] as $k => [$slot, $member]) {
            $scenarios[$slot - 1][1] = 'delivered';
            $scenarios[$slot - 1][2] = $member;
            $scenarios[$slot - 1][3] = $this->seeder->plusStore();
            $scenarios[$slot - 1][4] = $anchor->copy()->subDays(4 - $k)->setTime(13, 15 + $k);
            $scenarios[$slot - 1][5] = true;
        }
        // Oldest first: history is complete before the active orders take drivers.
        usort($scenarios, fn ($a, $b) => $a[4] <=> $b[4]);

        return $scenarios;
    }

    public function orders(): void
    {
        if (! PlatformSettings::get('orders.accepting_new')) {
            $this->seeder->warnings[] = 'Orders are paused (orders.accepting_new is off): the demo orders were not created.';

            return;
        }
        $orders = app(OrderAdminService::class);
        $builder = app(DemoOrderBuilder::class);
        $admin = $this->seeder->context->operator();
        // During seeding every demo driver is active and available; the
        // final states (busy, unavailable, inactive) are set afterwards.
        Driver::query()->where('phone', 'like', DemoData::PHONE_PREFIX.'%')
            ->update(['is_active' => true, 'availability' => Driver::AVAILABILITY_AVAILABLE]);

        $nextBusy = 1;
        foreach ($this->scenarios() as [$n, $kind, $customerN, $store, $at, $free]) {
            $number = HamaDemoSeeder::ORDER_PREFIX.sprintf('%04d', $n);
            if (Order::query()->where('order_number', $number)->exists()) {
                if (in_array($kind, ['assigned', 'picked_up'], true)) {
                    $nextBusy++;
                }

                continue;
            }
            $user = $this->seeder->customer($customerN);
            $branch = $store->branches->first();
            $address = UserAddress::query()->where('user_id', $user->id)->orderByDesc('is_default')->orderBy('id')->firstOrFail();
            $lines = $this->lines($store, $n);
            $options = ['currency' => OperationalMoney::currency()->code, 'address_id' => $address->id, 'free_delivery' => $free,
                'note' => $n % 6 === 0 ? 'طلب تجريبي: الرجاء الاتصال عند الوصول' : null];
            if ($kind === 'scheduled') {
                $options['scheduled_for'] = $this->seeder->context->anchor()->addDay()->setTime(13, 0);
            }

            try {
                DB::transaction(function () use ($builder, $orders, $admin, $number, $user, $branch, $lines, $options, $at, $kind, $n, &$nextBusy) {
                    $order = $this->seeder->context->at($at, fn () => $builder->submitLines($number, $user, $branch, $lines, $options));
                    $this->seeder->registry->register("order:{$number}", $order, 'created');
                    $this->steps($orders, $admin, $order, $kind, $at, $n, $nextBusy);
                });
                $this->seeder->counts['orders'] = ($this->seeder->counts['orders'] ?? 0) + 1;
            } catch (Throwable $e) {
                $this->seeder->warnings[] = "{$number} ({$kind}) not created: {$e->getMessage()}";
            }
        }
    }

    /** 1–3 lines from the store's demo menu; required option groups get their first option. */
    protected function lines(Store $store, int $n): array
    {
        $products = $this->demoBranchProducts($store);
        $lines = [];
        foreach (range(0, $n % 3) as $k) {
            $branchProduct = $products[($n * 5 + $k * 3) % $products->count()];
            if (isset($lines[$branchProduct->id])) {
                continue;
            }
            $optionIds = [];
            $groups = BranchProductOption::query()->where('branch_product_id', $branchProduct->id)->with('option')->get()
                ->groupBy(fn ($o) => $o->option->option_group_id);
            foreach ($groups as $options) {
                $group = $options->first()->option->group ?? null;
                $required = $group ? (int) $group->min_select >= 1 : false;
                if ($required || $n % 4 === 0) {
                    $optionIds[(int) $options->first()->product_option_id] = 1;
                }
            }
            $lines[$branchProduct->id] = ['branch_product_id' => $branchProduct->id, 'quantity' => 1 + ($n + $k) % 2, 'options' => $optionIds, 'notes' => null];
        }

        return array_values($lines);
    }

    protected function steps(OrderAdminService $orders, $admin, Order $order, string $kind, Carbon $at, int $n, int &$nextBusy): void
    {
        $key = 'demo:'.$order->order_number;
        $do = fn (int $minutes, callable $callback) => $this->seeder->context->at($at->copy()->addMinutes($minutes), $callback);
        $historyDriver = $this->seeder->driver(1 + ($n * 7) % 25);
        $assignTo = function (Order $o, Driver $driver) use ($orders, $admin) {
            return DeliveryOfferService::enabled()
                ? $orders->forceAssignDriver($o, $driver, $admin, 'Demo data: direct assignment')
                : $orders->assignDriver($o, $driver, $admin);
        };
        $deliver = function () use ($orders, $admin, $order, $do, $historyDriver, $assignTo) {
            $do(4, fn () => $orders->accept($order->fresh(), $admin));
            $do(12, fn () => $assignTo($order->fresh(), $historyDriver));
            $do(28, fn () => $orders->markPickedUp($order->fresh(), $historyDriver));
            $do(46, fn () => $orders->markDelivered($order->fresh(), $historyDriver));
        };

        switch ($kind) {
            case 'delivered':
                $deliver();
                break;
            case 'delivered_refund':
                $deliver();
                $do(120, fn () => app(RefundService::class)->refund(
                    OrderPayment::query()->where('order_id', $order->id)->whereHas('method', fn ($q) => $q->where('kind', 'cash'))->firstOrFail(),
                    Money::toStorage(Denomination::toStored(BigDecimal::of('50'), $order->currency)), 'missing_item', 'Demo: one item was missing', $admin, $key.':refund'));
                break;
            case 'delivered_request_rejected':
                $do(2, fn () => OrderCancellationRequest::create(['order_id' => $order->id, 'customer_note' => 'طلب إلغاء تجريبي']));
                $do(3, fn () => $orders->rejectCancellationRequest($this->pendingRequest($order), $admin, 'Demo: already being prepared'));
                $deliver();
                break;
            case 'cancel_customer':
                $do(2, fn () => $orders->cancelByCustomer($order->fresh(), 'Demo: ordered by mistake', $key.':cancel'));
                break;
            case 'cancel_admin':
                $reasons = ['product_unavailable', 'branch_unavailable', 'customer_unreachable', 'other'];
                $reason = $reasons[$n % count($reasons)];
                $do(6, fn () => $orders->cancelByAdmin($order->fresh(), $admin, ['reason_code' => $reason, 'note' => "Demo: {$reason}", 'idempotency_key' => $key.':cancel']));
                break;
            case 'cancel_request_approved':
                $do(2, fn () => OrderCancellationRequest::create(['order_id' => $order->id, 'customer_note' => 'أرغب بإلغاء الطلب (تجريبي)']));
                $do(5, fn () => $orders->approveCancellationRequest($this->pendingRequest($order), $admin, ['note' => 'Demo: approved', 'idempotency_key' => $key.':cancel']));
                break;
            case 'cancel_after_pickup':
                $do(4, fn () => $orders->accept($order->fresh(), $admin));
                $do(12, fn () => $assignTo($order->fresh(), $historyDriver));
                $do(28, fn () => $orders->markPickedUp($order->fresh(), $historyDriver));
                $do(40, fn () => $orders->cancelByAdmin($order->fresh(), $admin, ['reason_code' => 'customer_refused', 'note' => 'Demo: customer refused the order at the door',
                    'driver_handling' => 'returned_to_branch', 'idempotency_key' => $key.':cancel']));
                break;
            case 'pending_request':
                $do(3, fn () => OrderCancellationRequest::create(['order_id' => $order->id, 'customer_note' => 'هل يمكن إلغاء الطلب؟ (تجريبي)']));
                break;
            case 'accepted':
                $do(3, fn () => $orders->accept($order->fresh(), $admin));
                break;
            case 'assigned':
            case 'picked_up':
                $driver = $this->seeder->driver(min($nextBusy++, 11));
                $do(1, fn () => $orders->accept($order->fresh(), $admin));
                $do(2, fn () => $assignTo($order->fresh(), $driver));
                if ($kind === 'picked_up') {
                    $do(3, fn () => $orders->markPickedUp($order->fresh(), $driver));
                }
                break;
            default: // pending, scheduled
                break;
        }
    }

    protected function pendingRequest(Order $order): OrderCancellationRequest
    {
        return OrderCancellationRequest::query()->where('order_id', $order->id)->where('status', OrderCancellationRequest::STATUS_PENDING)->firstOrFail();
    }

    /* ------------------------------------------------------------- finance */

    /** Driver cash settlements per business day: most settled exactly, some partially paid, some still open. */
    public function settlements(): void
    {
        $service = app(DriverCashSettlementService::class);
        $admin = $this->seeder->context->operator();
        $currency = OperationalMoney::currency();
        $today = $this->seeder->context->anchor()->setTimezone(PlatformSettings::timezone())->toDateString();
        $days = Order::query()->where('order_number', 'like', HamaDemoSeeder::ORDER_PREFIX.'%')->where('status', OrderStatus::Delivered->value)
            ->whereNotNull('driver_id')->get(['driver_id', 'delivered_at'])
            ->map(fn ($o) => [$o->driver_id, Carbon::parse($o->delivered_at)->setTimezone(PlatformSettings::timezone())->toDateString(), $o->delivered_at])
            ->unique(fn ($r) => $r[0].'|'.$r[1])->filter(fn ($r) => $r[1] < $today)->sortBy(fn ($r) => $r[1].'|'.$r[0])->values();

        foreach ($days as $i => [$driverId, $date, $deliveredAt]) {
            if (DriverCashSettlement::query()->where('driver_id', $driverId)->where('currency_id', $currency->id)->whereDate('business_date', $date)->exists()) {
                continue;
            }
            $driver = Driver::findOrFail($driverId);
            $mode = $i % 8 === 0 ? 'open' : ($i % 8 === 3 ? 'short' : 'exact');
            try {
                $this->seeder->context->at(Carbon::parse($deliveredAt)->addHours(3), function () use ($service, $driver, $currency, $date, $admin, $mode) {
                    $settlement = $service->prepare($driver, $currency, $date, $admin);
                    if ($mode !== 'open' && BigDecimal::of((string) $settlement->expected_amount)->isPositive()) {
                        $received = $mode === 'exact' ? (string) $settlement->expected_amount
                            : (string) BigDecimal::of((string) $settlement->expected_amount)->multipliedBy('0.9')->toScale((int) $currency->decimals, RoundingMode::DOWN);
                        if (BigDecimal::of($received)->isPositive()) {
                            $service->recordPayment($settlement, $received, $mode === 'short' ? 'Demo: partial cash receipt' : null, $admin, (string) \Illuminate\Support\Str::uuid());
                        }
                    }
                });
                $this->seeder->counts['settlements'] = ($this->seeder->counts['settlements'] ?? 0) + 1;
            } catch (Throwable $e) {
                $this->seeder->warnings[] = "settlement {$driver->phone} {$date}: {$e->getMessage()}";
            }
        }
    }

    /* ---------------------------------------------------------- engagement */

    /** Ratings of delivered orders and drivers (a few hidden by moderation), favorites, notifications, suspended accounts. */
    public function engagement(): void
    {
        $ratings = app(OrderDriverRatingService::class);
        $moderation = app(RatingModerationService::class);
        $context = $this->seeder->context;
        $scores = [5, 5, 4, 5, 3, 4, 5, 2, 5, 4, 1, 5];
        $delivered = Order::query()->where('order_number', 'like', HamaDemoSeeder::ORDER_PREFIX.'%')
            ->where('status', OrderStatus::Delivered->value)->orderBy('id')->get();
        foreach ($delivered as $i => $order) {
            if ($i % 3 === 2 || OrderRating::query()->where('order_id', $order->id)->exists()) {
                continue; // about a third stays unrated
            }
            $score = $scores[$i % count($scores)];
            $user = User::findOrFail($order->user_id);
            $comment = self::COMMENTS[$score][$user->language === 'en' ? 1 : 0];
            $at = Carbon::parse($order->delivered_at)->addHours(1 + $i % 5);
            try {
                $rating = $context->at($at, fn () => $ratings->saveOrderRating($user, $order->id, $score, $comment));
                $driverRating = $context->at($at, fn () => $ratings->saveDriverRating($user, $order->id, max(1, min(5, $score + ($i % 2 ? 0 : -1) ?: 1)), 'تقييم تجريبي للسائق / demo driver rating'));
                if ($score === 1) {
                    $context->at($at->copy()->addHours(2), fn () => $moderation->setHidden($rating, $context->operator(), true, 'Demo: abusive language'));
                    $context->at($at->copy()->addHours(2), fn () => $moderation->setHidden($driverRating, $context->operator(), true, 'Demo: abusive language'));
                }
                $this->seeder->counts['ratings'] = ($this->seeder->counts['ratings'] ?? 0) + 1;
            } catch (Throwable $e) {
                $this->seeder->warnings[] = "rating {$order->order_number}: {$e->getMessage()}";
            }
        }

        // Favorites: two demo products for each of the first 25 customers.
        $stores = $this->seeder->orderStores();
        foreach (range(1, 25) as $n) {
            $products = $this->demoBranchProducts($stores[$n % $stores->count()]);
            foreach ($products->take(2) as $branchProduct) {
                DB::table('favorites')->insertOrIgnore(['user_id' => $this->seeder->customer($n)->id, 'product_id' => $branchProduct->product_id,
                    'created_at' => $context->anchor()->subDays($n % 9)]);
            }
        }

        $this->notifications();

        // Varied account states: customers 46 and 47 are suspended by an admin.
        foreach ([46, 47] as $n) {
            $user = $this->seeder->customer($n);
            if ($user->account_status !== User::ACCOUNT_SUSPENDED) {
                $context->at($context->anchor()->subDays(3), fn () => app(CustomerAccountService::class)->suspend($user, $context->operator(), 'Demo: suspended test account'));
            }
        }
    }

    /** Stored in-app notifications for demo customers (rows only: nothing is sent). */
    protected function notifications(): void
    {
        $events = [
            ['order.delivered', ['ar' => 'تم توصيل طلبك. بالهناء! (إشعار تجريبي)', 'en' => 'Your order was delivered. Enjoy! (demo notification)']],
            ['order.picked_up', ['ar' => 'طلبك في الطريق إليك. (إشعار تجريبي)', 'en' => 'Your order is on its way. (demo notification)']],
            ['order.cancelled', ['ar' => 'تم إلغاء طلبك. (إشعار تجريبي)', 'en' => 'Your order was cancelled. (demo notification)']],
            ['plus.renewed', ['ar' => 'تم تجديد اشتراكك في بلس. (إشعار تجريبي)', 'en' => 'Your PLUS membership was renewed. (demo notification)']],
            ['marketing.offer', ['ar' => 'عروض تجريبية جديدة على الحلويات. (إشعار تجريبي)', 'en' => 'New demo offers on sweets. (demo notification)']],
        ];
        $builder = app(DemoOrderBuilder::class);
        $anchor = $this->seeder->context->anchor();
        foreach (range(1, 30) as $n) {
            $user = $this->seeder->customer($n);
            foreach ([0, 1] as $k) {
                [$event, $message] = $events[($n + $k * 2) % count($events)];
                $id = $builder->uuid("hama-notification:{$n}:{$k}");
                if (DB::table('notifications')->where('id', $id)->exists()) {
                    continue;
                }
                $at = $anchor->copy()->subHours(2 + $n * 3 + $k * 20);
                DB::table('notifications')->insert([
                    'id' => $id, 'type' => 'App\\Notifications\\Demo\\'.str_replace('.', '', ucwords($event, '.')),
                    'notifiable_type' => $user->getMorphClass(), 'notifiable_id' => $user->id,
                    'data' => json_encode(['event' => $event, 'message' => $message, 'generated_demo' => true], JSON_UNESCAPED_UNICODE),
                    'read_at' => ($n + $k) % 3 === 0 ? null : $at->copy()->addMinutes(10), 'created_at' => $at, 'updated_at' => $at,
                ]);
                $this->seeder->counts['notifications'] = ($this->seeder->counts['notifications'] ?? 0) + 1;
            }
        }
    }

    /* ------------------------------------------------------------- drivers */

    /**
     * Final driver states: 1–11 available (busy with the active demo orders),
     * 12–18 available and free, 19–25 unavailable (offline), 26–30 inactive.
     * Positions near Hama neighbourhoods so the live map shows them.
     */
    public function driverStates(): void
    {
        $anchor = $this->seeder->context->anchor();
        foreach (range(1, HamaDemoSeeder::DRIVERS) as $n) {
            $driver = $this->seeder->driver($n);
            [$lat, $lng] = $this->seeder->position("driver|{$n}");
            $online = $n <= 18;
            $driver->forceFill([
                'is_active' => $n <= 25,
                'availability' => $online ? Driver::AVAILABILITY_AVAILABLE : Driver::AVAILABILITY_OFFLINE,
                'last_lat' => $lat, 'last_lng' => $lng,
                'last_location_at' => $online ? $anchor->copy()->subMinutes(1 + $n % 4) : $anchor->copy()->subHours(5 + $n),
            ])->save();
        }
    }
}
