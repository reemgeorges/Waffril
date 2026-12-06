<?php

namespace Database\Seeders\HamaDemo;

use App\Models\Branch;
use App\Models\BranchOpeningHour;
use App\Models\BranchProduct;
use App\Models\BranchProductOption;
use App\Models\Category;
use App\Models\City;
use App\Models\DeliveryFeeRule;
use App\Models\Driver;
use App\Models\Product;
use App\Models\ProductOption;
use App\Models\ProductOptionGroup;
use App\Models\Store;
use App\Models\User;
use App\Models\UserAddress;
use App\Services\Currency\OperationalMoney;
use App\Services\Demo\DemoRegistry;
use App\Services\Model\DeliveryFeeRule\DeliveryFeeRuleService;
use App\Support\Demo\DemoData;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Database\Seeders\Demo\DemoContext;
use Database\Seeders\Demo\DemoRegionSeeder;
use Database\Seeders\Demo\Geo\NearestCentrePartition;
use Database\Seeders\WaffrliDemoSeeder;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * WAFFRLI (2026-12-06) — DEMO data on top of the REAL Hama catalogue (the
 * 411 stores of HamaRealCatalogSeeder), for testing the apps and the admin
 * panel end to end. Run it through the command, never as a side effect:
 *
 *   php artisan waffrli:demo-data seed      (status | purge | credentials)
 *
 * What it adds (all of it registered in demo_records, see DemoData):
 *  - a demo menu of 15–30 products for every Hama store, matching its
 *    category, with AR/EN names and descriptions, internal categories
 *    ("demo-hama-…"), options, branch prices converted with the exchange
 *    rate stored in the database, availability, and an illustrative image
 *    from the licensed Hama photo library (waffrli:catalog-media);
 *  - an illustrative logo for stores that have none (registered as a
 *    change: the purge puts back the empty logo);
 *  - 50 demo customers and 30 demo drivers in Hama (fictional names,
 *    fictional +1 202 555 numbers, e-mails at demo.waffrli.test);
 *  - 200 demo orders through the real checkout and order services, with
 *    payments, cancellations, refunds, cash settlements, ratings, offers,
 *    banners, PLUS plans and memberships, notifications, FAQs and a DRAFT
 *    terms page (HamaDemoActivity, HamaDemoPlusContent).
 *
 * What it never does: modify or delete a real store, branch, area or photo
 * (only the registered, reversible changes listed in the docs), send an
 * SMS, push or e-mail, or create anything a real customer can order.
 */
class HamaDemoSeeder extends Seeder
{
    public const ORDER_PREFIX = 'DEMO-HM-';

    public const CUSTOMERS = 50;

    public const DRIVERS = 30;

    /** Customer n has DemoContext::phone(CUSTOMER_PHONE + n) = +1 202 555 03nn; driver n: 04nn. */
    public const CUSTOMER_PHONE = 200;

    public const DRIVER_PHONE = 300;

    /** Stores (per category) whose branch is opened for demo orders, with round-the-clock demo hours. */
    public const ORDER_STORES = ['hama-grills' => 4, 'hama-pizza-fast-food' => 6, 'hama-restaurants' => 6, 'hama-sweets-bakeries' => 4,
        'hama-cafes-juices' => 4, 'hama-supermarkets' => 8, 'hama-pharmacies' => 4];

    /** City fee bands in NEW SYP when the city has none: [from km, to km, base, per km]. */
    public const FEE_BANDS = [[0, 3, '75', '10'], [3, 6, '105', '12'], [6, 12, '141', '14'], [12, 25, '225', '15']];

    /**
     * TESTS ONLY (never set by waffrli:demo-data): also create the demo
     * customers and everything that needs a customer (orders, payments,
     * ratings, settlements, PLUS memberships, favorites, notifications) and
     * open the order stores' branches. Production gets none of it: no demo
     * customer, and nothing is ever created in the name of a real one.
     */
    public bool $withCustomers = false;

    /** Tests only: limit the stores that get a demo menu to the first N of each category. */
    public ?int $storesPerCategory = null;

    /** @var Collection<int, Store>|null */
    protected ?Collection $storeCache = null;

    /** @var Collection<int, Store>|null */
    protected ?Collection $orderStoreCache = null;

    public DemoContext $context;

    public DemoRegistry $registry;

    public City $city;

    /** @var array<string, mixed>|null */
    public ?array $data = null;

    /** @var array<string, mixed> hama.json (centres, boundary) */
    public array $geo;

    /** @var array<string, int> */
    public array $counts = [];

    /** @var list<string> */
    public array $warnings = [];

    /** @var list<string> */
    public array $adjustedPrices = [];

    public function run(): void
    {
        $this->registry = app(DemoRegistry::class);
        $this->data = require __DIR__.'/data/catalogue.php';
        $this->geo = DemoRegionSeeder::data('hama.json');

        WaffrliDemoSeeder::inDemoEnvironment(function (DemoContext $context) {
            $this->context = $context;
            $this->preflight();
            $context->at($context->anchor()->subDays(40), function () {
                $this->catalogue();
                $this->logos();
                $this->drivers();
                if ($this->withCustomers) {
                    $this->orderBranches();
                    $this->customers();
                }
            });
            $activity = new HamaDemoActivity($this);
            $plus = new HamaDemoPlusContent($this);
            $plus->plans();
            $activity->offersAndBanners();
            if ($this->withCustomers) {
                $plus->memberships();
                $activity->orders();
                $activity->settlements();
                $activity->engagement();
            }
            $plus->content();
            $activity->driverStates();
        });
    }

    /* ------------------------------------------------------------ preflight */

    protected function preflight(): void
    {
        $city = City::query()->where('name->en', 'Hama')->first();
        if (! $city) {
            throw new RuntimeException('The Hama city is missing: the demo data is added to the real Hama catalogue (HamaRealCatalogSeeder), which must be imported first.');
        }
        $this->city = $city;
        if ($this->stores()->isEmpty()) {
            throw new RuntimeException('No Hama store found (slug "hama-…" in a "hama-…" store category). Import the real Hama catalogue first.');
        }
        if (OperationalMoney::currency() === null || OperationalMoney::rate() === null) {
            throw new RuntimeException('No operational currency with a stored exchange rate: demo prices are converted with the rate stored in the database.');
        }
        $missing = array_values(array_filter($this->imagePaths(), fn ($path) => ! Storage::disk('public')->exists($path)));
        if ($missing !== []) {
            throw new RuntimeException('The licensed Hama photo library is incomplete on the media disk (run `php artisan waffrli:catalog-media database/seeders/Real/data/hama/media --download` first). Missing: '.implode(', ', array_slice($missing, 0, 8)).(count($missing) > 8 ? ' …' : ''));
        }
    }

    /** Every library image the demo uses (products and logos). @return list<string> */
    public function imagePaths(): array
    {
        $this->data ??= require __DIR__.'/data/catalogue.php';
        $refs = [];
        foreach ($this->data['templates'] as $templates) {
            foreach ($templates as $t) {
                $refs[$t[7]] = true;
            }
        }
        foreach ($this->data['logo_pool'] as $pool) {
            foreach ($pool as $ref) {
                $refs[$ref] = true;
            }
        }

        return array_map(fn ($ref) => $this->image($ref), array_keys($refs));
    }

    /** "p:key" → products library, "c:slug" → category picture (paths on the public disk). */
    public function image(string $ref): string
    {
        [$kind, $key] = explode(':', $ref, 2);

        return $kind === 'c' ? "hama/illustrative/categories/{$key}.webp" : "hama/illustrative/products/{$key}.webp";
    }

    /** The real Hama stores, in a stable order, with their Hama category and branch. */
    public function stores(): Collection
    {
        if ($this->storeCache !== null) {
            return $this->storeCache;
        }
        $stores = Store::query()->where('slug', 'like', 'hama-%')
            ->whereHas('categories', fn ($q) => $q->where('slug', 'like', 'hama-%'))
            ->with(['categories', 'branches'])->orderBy('id')->get();
        if ($this->storesPerCategory !== null) {
            $stores = $stores->groupBy(fn (Store $s) => $this->categoryOf($s))
                ->flatMap(fn ($group) => $group->take($this->storesPerCategory))->sortBy('id')->values();
        }

        return $this->storeCache = $stores;
    }

    public function categoryOf(Store $store): ?string
    {
        foreach ($store->categories->sortBy('id') as $category) {
            if (isset($this->data['templates'][$category->slug])) {
                return $category->slug;
            }
        }

        return null;
    }

    /* ------------------------------------------------------------ catalogue */

    protected function catalogue(): void
    {
        $categories = $this->internalCategories();
        foreach ($this->stores() as $store) {
            $slug = $this->categoryOf($store);
            if ($slug === null || $store->branches->isEmpty()) {
                $this->warnings[] = "{$store->slug}: no Hama category or no branch; no demo menu";

                continue;
            }
            DB::transaction(function () use ($store, $slug, $categories) {
                foreach ($this->menu($store, $slug) as $template) {
                    $this->product($store, $template, $categories);
                }
            });
        }
    }

    /** A deterministic 15–30 product subset of the category's templates. @return list<array> */
    public function menu(Store $store, string $category): array
    {
        $templates = $this->data['templates'][$category];
        $size = min(count($templates), 15 + crc32('size|'.$store->slug) % 16);
        usort($templates, fn ($a, $b) => crc32($store->slug.'|'.$a[0]) <=> crc32($store->slug.'|'.$b[0]));

        return array_slice($templates, 0, $size);
    }

    /** @return array<string, int> suffix => category id */
    protected function internalCategories(): array
    {
        $root = $this->registry->created('category:demo-hama', fn () => Category::withTrashed()->where('slug', 'demo-hama')->first()
            ?? Category::create(['name' => ['ar' => 'منتجات تجريبية', 'en' => 'Demo products'], 'slug' => 'demo-hama',
                'description' => ['ar' => 'تصنيف داخلي للمنتجات التجريبية.', 'en' => 'Internal category of the demo products.'],
                'sort_order' => 900, 'is_active' => true]));
        $ids = [];
        $sort = 900;
        foreach ($this->data['categories'] as $suffix => [$ar, $en]) {
            $slug = "demo-hama-{$suffix}";
            $ids[$suffix] = $this->registry->created("category:{$slug}", fn () => Category::withTrashed()->where('slug', $slug)->first()
                ?? Category::create(['name' => ['ar' => $ar, 'en' => $en], 'slug' => $slug, 'parent_id' => $root->id, 'sort_order' => ++$sort, 'is_active' => true]))->id;
        }

        return $ids;
    }

    protected function product(Store $store, array $template, array $categories): void
    {
        [$key, $ar, $en, $descAr, $descEn, $price, $category, $image, $presets] = $template;
        $registryKey = "product:{$store->slug}:{$key}";
        if ($this->registry->find($registryKey) !== null) {
            return;
        }

        $product = Product::create([
            'store_id' => $store->id, 'name' => ['ar' => $ar, 'en' => $en],
            'description' => ['ar' => "{$descAr} — منتج تجريبي للعرض والاختبار فقط، والسعر توضيحي.", 'en' => "{$descEn} — Demo product for display and testing only; the price is illustrative."],
            'image' => $this->image($image), 'is_active' => true,
        ]);
        $product->categories()->sync([$categories[$category]]);
        $this->registry->register($registryKey, $product, 'created');
        $this->counts['products'] = ($this->counts['products'] ?? 0) + 1;

        $options = [];
        $groupSort = 0;
        foreach ($presets as $presetKey) {
            [$gAr, $gEn, $kind, $min, $max, $presetOptions] = DemoRegionSeeder::OPTION_PRESETS[$presetKey];
            $group = ProductOptionGroup::create([
                'product_id' => $product->id, 'name' => ['ar' => $gAr, 'en' => $gEn],
                'kind' => $kind, 'min_select' => $min, 'max_select' => $max, 'sort_order' => ++$groupSort, 'is_active' => true,
            ]);
            $optionSort = 0;
            foreach ($presetOptions as $optionKey => [$oAr, $oEn, $delta]) {
                $options[] = [ProductOption::create([
                    'option_group_id' => $group->id, 'product_id' => $product->id,
                    'name' => ['ar' => $oAr, 'en' => $oEn], 'max_quantity' => $kind === 'addon' ? 2 : 1,
                    'sort_order' => ++$optionSort, 'is_active' => true,
                ]), $delta, $optionKey];
            }
        }

        $storePrice = $this->vary($price, $store->slug.'|'.$key);
        foreach ($store->branches as $branch) {
            $branchProduct = BranchProduct::create([
                'branch_id' => $branch->id, 'product_id' => $product->id, 'store_id' => $store->id,
                'price' => $this->base($storePrice, "{$store->slug}/{$key}"),
                // About one product in ten is shown as temporarily unavailable.
                'is_available' => crc32('available|'.$store->slug.'|'.$key) % 10 !== 0,
            ]);
            foreach ($options as [$option, $delta, $optionKey]) {
                BranchProductOption::create([
                    'branch_product_id' => $branchProduct->id, 'product_id' => $product->id, 'product_option_id' => $option->id,
                    'price_delta' => $this->base($delta, "{$store->slug}/{$key}/{$optionKey}"),
                    'is_available' => true,
                ]);
            }
        }
    }

    /** The template price ±10 % per store, rounded like a shop price (new SYP). */
    public function vary(string $price, string $seed): string
    {
        $factor = BigDecimal::of(90 + crc32($seed) % 21)->dividedBy(100, 2);
        $value = BigDecimal::of($price)->multipliedBy($factor);
        $step = $value->isLessThan(200) ? 5 : ($value->isLessThan(1000) ? 10 : 50);

        return (string) BigDecimal::max($value->dividedBy($step, 0, RoundingMode::HALF_UP)->multipliedBy($step), BigDecimal::of($step));
    }

    /**
     * A NEW-SYP amount → the exact stored base amount, with the exchange rate
     * stored in the database (OperationalMoney::toBase, as the admin panel).
     * When no exact base amount exists the nearest shop-like amount is used
     * and reported (DemoRegionSeeder::base, same steps).
     */
    public function base(string $newSyp, string $what = ''): string
    {
        $value = BigDecimal::of($newSyp);
        if ($value->isZero()) {
            return '0';
        }
        $offsets = $value->isLessThan(200) ? [0, 5, -5, 10, -10, 15, -15, 20, -20]
            : ($value->isLessThan(1000) ? [0, -10, 10, -20, 20, -25, 25, -30, 30, 5, -5] : [0, -50, 50, -25, 25, -100, 100, -10, 10]);
        foreach ($offsets as $offset) {
            $candidate = $value->plus($offset);
            if ($candidate->isNegativeOrZero()) {
                continue;
            }
            $exact = OperationalMoney::toBase((string) $candidate)['exact'];
            if ($exact !== null) {
                if ($offset !== 0 && count($this->adjustedPrices) < 50) {
                    $this->adjustedPrices[] = trim("{$what} {$newSyp} → {$candidate}");
                }

                return $exact;
            }
        }

        throw new RuntimeException("No exactly storable amount near {$newSyp} SYP ({$what}).");
    }

    /* -------------------------------------------------------- logos, branches */

    /** Stores without a logo get an illustrative picture of their category (reversible change). */
    protected function logos(): void
    {
        foreach ($this->stores() as $store) {
            $category = $this->categoryOf($store);
            if ($category === null || filled($store->logo)) {
                continue;
            }
            $pool = $this->data['logo_pool'][$category];
            $this->registry->change("store-logo:{$store->slug}", $store, ['logo' => $this->image($pool[crc32('logo|'.$store->slug) % count($pool)])]);
            $this->counts['illustrative_logos'] = ($this->counts['illustrative_logos'] ?? 0) + 1;
        }
    }

    /** The store where PLUS members' free-delivery orders go (a grill with PLUS benefits and an offer). */
    public function plusStore(): Store
    {
        return $this->orderStores()->first(fn (Store $s) => $this->categoryOf($s) === 'hama-grills') ?? $this->orderStores()->first();
    }

    /** The stores used for demo orders, per category (deterministic, stores without real opening hours first). */
    public function orderStores(): Collection
    {
        if ($this->orderStoreCache !== null) {
            return $this->orderStoreCache;
        }
        // Real opening hours = hours the demo did not add (stable across re-runs).
        $demoHours = DB::table('demo_records')->where('demo_key', 'like', 'hours:%')->pluck('model_id')->all();
        $withRealHours = BranchOpeningHour::query()->whereNotIn('id', $demoHours)->distinct()->pluck('branch_id')->flip()->all();
        $byCategory = $this->stores()->groupBy(fn (Store $s) => $this->categoryOf($s));
        $picked = collect();
        foreach (self::ORDER_STORES as $category => $count) {
            $candidates = ($byCategory[$category] ?? collect())->filter(fn (Store $s) => $s->branches->isNotEmpty())
                ->sortBy(fn (Store $s) => [isset($withRealHours[$s->branches->first()->id]) ? 1 : 0, crc32('order-store|'.$s->slug)]);
            $picked = $picked->merge($candidates->take($count));
        }

        return $this->orderStoreCache = $picked->values();
    }

    /**
     * Branches of the order stores accept orders (the real catalogue imports
     * them closed) and get demo round-the-clock hours when they have none.
     * Both are reversible: the purge closes them again and removes the hours.
     * Delivery fee bands are added for Hama only when the city has none.
     */
    protected function orderBranches(): void
    {
        foreach ($this->orderStores() as $store) {
            $branch = $store->branches->first();
            if (! $branch->is_accepting_orders) {
                $this->registry->change("branch-accepting:{$branch->id}", $branch, ['is_accepting_orders' => true]);
            }
            if (! BranchOpeningHour::query()->where('branch_id', $branch->id)->exists()) {
                foreach (range(0, 6) as $day) {
                    $this->registry->created("hours:{$branch->id}:{$day}", fn () => BranchOpeningHour::create([
                        'branch_id' => $branch->id, 'day_of_week' => $day, 'opens_at' => '00:00:00', 'closes_at' => '23:59:59',
                    ]));
                }
            }
        }

        if (! DeliveryFeeRule::query()->where('city_id', $this->city->id)->whereNull('delivery_area_id')->exists()) {
            $service = app(DeliveryFeeRuleService::class);
            foreach (self::FEE_BANDS as [$from, $to, $base, $perKm]) {
                $this->registry->created("fee-rule:hama:{$from}", function () use ($service, $from, $to, $base, $perKm) {
                    $service->persist([
                        'city_id' => $this->city->id, 'delivery_area_id' => null,
                        'distance_from_km' => $from, 'distance_to_km' => $to,
                        'base_fee' => $this->base($base, "fee {$from}-{$to} km"), 'per_km_fee' => $this->base($perKm, "fee {$from}-{$to} km per km"),
                        'is_active' => true,
                    ], null, $this->context->operator()->id);

                    return DeliveryFeeRule::query()->where('city_id', $this->city->id)->whereNull('delivery_area_id')->where('distance_from_km', $from)->latest('id')->firstOrFail();
                });
            }
        }
    }

    /* --------------------------------------------------------------- people */

    public const FIRST_NAMES = ['أحمد', 'محمد', 'سارة', 'ليلى', 'عمر', 'رنا', 'خالد', 'هبة', 'يوسف', 'نور', 'سامر', 'ديما', 'مازن', 'ريم', 'باسل',
        'لمى', 'طارق', 'جود', 'فراس', 'آلاء', 'وسيم', 'ميس', 'حسام', 'روان', 'غيث'];

    public const LAST_NAMES = ['الحموي', 'العلي', 'الخطيب', 'الشامي', 'الحسن', 'القاسم', 'الأحمد', 'الزعبي', 'العمر', 'السيد', 'النجار',
        'الحلبي', 'المصري', 'الدرويش', 'الصباغ', 'البيطار', 'الكيلاني', 'العظم', 'الطيار', 'الجندي'];

    /** Latin transliterations of FIRST_NAMES / LAST_NAMES (English-language accounts). */
    public const FIRST_NAMES_EN = ['Ahmad', 'Mohammad', 'Sara', 'Layla', 'Omar', 'Rana', 'Khaled', 'Hiba', 'Yousef', 'Nour', 'Samer', 'Dima', 'Mazen', 'Reem', 'Basel',
        'Lama', 'Tarek', 'Joud', 'Firas', 'Alaa', 'Wassim', 'Mais', 'Hussam', 'Rawan', 'Ghaith'];

    public const LAST_NAMES_EN = ['Al-Hamawi', 'Al-Ali', 'Al-Khatib', 'Al-Shami', 'Al-Hasan', 'Al-Qasem', 'Al-Ahmad', 'Al-Zoubi', 'Al-Omar', 'Al-Sayed', 'Al-Najjar',
        'Al-Halabi', 'Al-Masri', 'Al-Darwish', 'Al-Sabbagh', 'Al-Bitar', 'Al-Kilani', 'Al-Azm', 'Al-Tayyar', 'Al-Jundi'];

    public static function customerEmail(int $n): string
    {
        return sprintf('hama-demo-customer-%02d@%s', $n, DemoData::EMAIL_DOMAIN);
    }

    public static function customerPhone(int $n): string
    {
        return DemoContext::phone(self::CUSTOMER_PHONE + $n);
    }

    public static function driverPhone(int $n): string
    {
        return DemoContext::phone(self::DRIVER_PHONE + $n);
    }

    public function customer(int $n): User
    {
        return User::query()->where('email', self::customerEmail($n))->firstOrFail();
    }

    public function driver(int $n): Driver
    {
        return Driver::query()->where('phone', self::driverPhone($n))->firstOrFail();
    }

    /** A demo position near a Hama centre (inside the city boundary). @return array{0: float, 1: float} */
    public function position(string $seed): array
    {
        $keys = array_keys($this->geo['centres']);
        $centre = $this->geo['centres'][$keys[crc32('centre|'.$seed) % count($keys)]];
        $north = (crc32('n|'.$seed) % 400) - 200;
        $east = (crc32('e|'.$seed) % 400) - 200;
        $lat = (float) $centre['lat'] + $north / 111320;
        $lng = (float) $centre['lng'] + $east / (111320 * cos(deg2rad((float) $centre['lat'])));
        if (! NearestCentrePartition::contains($this->geo['boundary'], $lat, $lng)) {
            [$lat, $lng] = [(float) $centre['lat'], (float) $centre['lng']];
        }

        return [round($lat, 7), round($lng, 7)];
    }

    /** The centre (neighbourhood) of a seed, for labels. @return array{ar: string, en: string} */
    public function centre(string $seed): array
    {
        $keys = array_keys($this->geo['centres']);
        $centre = $this->geo['centres'][$keys[crc32('centre|'.$seed) % count($keys)]];

        return ['ar' => $centre['ar'], 'en' => $centre['en']];
    }

    protected function customers(): void
    {
        $labels = [['المنزل', 'Home'], ['العمل', 'Work'], ['بيت الأهل', 'Family home']];
        foreach (range(1, self::CUSTOMERS) as $n) {
            $email = self::customerEmail($n);
            $first = $n - 1;
            $last = ($n * 7) % count(self::LAST_NAMES);
            $language = $n % 5 === 0 ? 'en' : 'ar';
            [$firstName, $lastName] = $language === 'ar'
                ? [self::FIRST_NAMES[$first % count(self::FIRST_NAMES)], self::LAST_NAMES[$last]]
                : [self::FIRST_NAMES_EN[$first % count(self::FIRST_NAMES_EN)], self::LAST_NAMES_EN[$last]];
            $user = $this->registry->created("customer:{$n}", function () use ($email, $n, $firstName, $lastName, $language) {
                $user = User::withTrashed()->where('email', $email)->first() ?? User::create([
                    'name' => "{$firstName} {$lastName}", 'first_name' => $firstName, 'last_name' => $lastName,
                    'email' => $email, 'email_verified_at' => now(), 'password' => DemoContext::unusablePassword(),
                    'phone' => self::customerPhone($n), 'language' => $language, 'is_active' => true, 'otp_channel' => 'sms',
                ]);
                // Customers 48–50 never finished their profile (varied account states).
                $user->forceFill(['phone_verified_at' => now(), 'profile_completed_at' => $n >= 48 ? null : now()])->save();

                return $user;
            });

            if (! UserAddress::query()->where('user_id', $user->id)->exists()) {
                foreach (range(0, $n % 3 === 0 ? 1 : 0) as $i) {
                    [$lat, $lng] = $this->position("customer|{$n}|{$i}");
                    $centre = $this->centre("customer|{$n}|{$i}");
                    UserAddress::create([
                        'user_id' => $user->id, 'city_id' => $this->city->id,
                        'label' => $labels[$i][$language === 'ar' ? 0 : 1],
                        'address_line' => $language === 'ar' ? "{$centre['ar']}، حماة (عنوان تجريبي)" : "{$centre['en']}, Hama (demo address)",
                        'details' => $language === 'ar' ? 'بناء تجريبي، الطابق '.(1 + $n % 4) : 'Demo building, floor '.(1 + $n % 4),
                        'lat' => $lat, 'lng' => $lng, 'is_default' => $i === 0,
                    ]);
                }
            }
        }
        $this->counts['customers'] = self::CUSTOMERS;
    }

    protected function drivers(): void
    {
        $vehicles = ['motorcycle', 'motorcycle', 'motorcycle', 'car', 'bicycle'];
        foreach (range(1, self::DRIVERS) as $n) {
            $phone = self::driverPhone($n);
            $this->registry->created("driver:{$n}", fn () => Driver::withTrashed()->where('phone', $phone)->first() ?? Driver::create([
                'name' => self::FIRST_NAMES[($n * 3) % count(self::FIRST_NAMES)].' '.self::LAST_NAMES[($n * 11) % count(self::LAST_NAMES)].' (تجريبي)',
                'phone' => $phone, 'password' => DemoContext::unusablePassword(),
                'city_id' => $this->city->id, 'vehicle_type' => $vehicles[$n % count($vehicles)],
                'vehicle_plate' => sprintf('DEMO-HM-%03d', 400 + $n),
                'is_active' => true, 'availability' => Driver::AVAILABILITY_AVAILABLE, 'language' => 'ar',
            ]));
        }
        $this->counts['drivers'] = self::DRIVERS;
    }
}
