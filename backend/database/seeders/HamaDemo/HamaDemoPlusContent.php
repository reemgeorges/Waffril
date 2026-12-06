<?php

namespace Database\Seeders\HamaDemo;

use App\Models\ContentPage;
use App\Models\Faq;
use App\Models\PlusMembership;
use App\Models\PlusPlan;
use App\Models\PlusRequest;
use App\Models\PlusStoreDiscount;
use App\Models\User;
use App\Services\Plus\PlusService;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * WAFFRLI (2026-12-06) — Hama demo PLUS (three "demo-" plans, store
 * benefits, 20 members with current and past cycles, free-delivery
 * quotas, requests in every state) built ONLY through PlusService, and
 * the AR/EN help content (FAQs, a DRAFT terms page). See HamaDemoSeeder.
 *
 * Demo plans are offered to demo customers only (DemoData::plansFor).
 */
class HamaDemoPlusContent
{
    /** code => [ar, en, description ar, description en, price (new SYP), sort] */
    public const PLANS = [
        'demo-hama-plus-basic' => ['بلس الأساسي (تجريبي)', 'PLUS Basic (demo)',
            'توصيلات مجانية كل شهر وخصومات لدى متاجر مختارة في حماة. خطة تجريبية للاختبار فقط.',
            'Free deliveries every month and discounts at selected Hama stores. Demo plan, for testing only.', '650', 1],
        'demo-hama-plus-gold' => ['بلس الذهبي (تجريبي)', 'PLUS Gold (demo)',
            'خصومات أعلى لدى المطاعم والحلويات، وأولوية خصم بلس على العروض العامة. خطة تجريبية للاختبار فقط.',
            'Bigger discounts at restaurants and sweet shops; the PLUS discount takes priority over general offers. Demo plan, for testing only.', '1300', 2],
        'demo-hama-plus-family' => ['بلس العائلة (تجريبي)', 'PLUS Family (demo)',
            'للعائلات التي تطلب كثيراً: خصومات على السوبرماركت والصيدليات. خطة تجريبية للاختبار فقط.',
            'For families who order often: discounts at supermarkets and pharmacies. Demo plan, for testing only.', '1950', 3],
    ];

    public function __construct(protected HamaDemoSeeder $seeder) {}

    /* ---------------------------------------------------------------- PLUS */

    public function plans(): void
    {
        $admin = $this->seeder->context->operator();
        $stores = $this->seeder->orderStores();
        $byCategory = $stores->groupBy(fn ($s) => $this->seeder->categoryOf($s));
        $benefits = [
            'demo-hama-plus-basic' => [['hama-grills', 'percent', '5', '60', null], ['hama-cafes-juices', 'percent', '5', '30', null]],
            'demo-hama-plus-gold' => [['hama-grills', 'percent', '10', '150', null], ['hama-sweets-bakeries', 'percent', '10', '120', null],
                ['hama-restaurants', 'fixed', '50', null, '500'], ['hama-pizza-fast-food', 'percent', '8', '100', null]],
            'demo-hama-plus-family' => [['hama-supermarkets', 'percent', '7', '200', '800'], ['hama-pharmacies', 'fixed', '40', null, '300'],
                ['hama-grills', 'percent', '12', '200', null]],
        ];
        foreach (self::PLANS as $code => [$ar, $en, $descAr, $descEn, $price, $sort]) {
            $plan = $this->seeder->context->at($this->seeder->context->anchor()->subDays(70), fn () => $this->seeder->registry->created("plus-plan:{$code}",
                fn () => PlusPlan::withTrashed()->where('code', $code)->first() ?? PlusPlan::create([
                    'code' => $code, 'name' => ['ar' => $ar, 'en' => $en], 'description' => ['ar' => $descAr, 'en' => $descEn],
                    'default_duration_days' => 30, 'free_deliveries_per_cycle' => 4,
                    'display_price' => $this->seeder->base($price, "plan {$code}"), 'is_active' => true, 'sort_order' => 900 + $sort,
                ])));
            foreach ($benefits[$code] as $i => [$category, $type, $value, $max, $min]) {
                $store = ($byCategory[$category] ?? collect())->first();
                if (! $store) {
                    continue;
                }
                $this->seeder->registry->created("plus-benefit:{$code}:{$i}", fn () => PlusStoreDiscount::create([
                    'plus_plan_id' => $plan->id, 'store_id' => $store->id, 'is_excluded' => false,
                    'discount_type' => $type, 'discount_value' => $type === 'percent' ? $value : $this->seeder->base($value, 'plus fixed'),
                    'max_discount_amount' => $max !== null ? $this->seeder->base($max, 'plus max') : null,
                    'min_order_amount' => $min !== null ? $this->seeder->base($min, 'plus min') : null,
                    'approved_by_admin_id' => $admin->id, 'is_active' => true,
                ]));
            }
        }
    }

    /**
     * 20 members (customers 1–20) and requests-only customers (21–27):
     *  1  gold, monthly, renewed; 2 free deliveries in the current cycle (both used: exhausted);
     *     pending plan-change request
     *  2  family, monthly, renewed; 4 free deliveries (one used: partial)
     *  3  basic, monthly; default quota (one used)
     *  4–9   monthly, active (4–6 renewed: one past and one current cycle)
     *  10–11 custom 20 days: two expired cycles and an active one
     *  12–13 one-time, active
     *  14–15 active with a pending cancellation request
     *  16–17 cancelled at their request (ended)
     *  18–19 one-time, expired (ended)
     *  20    active with a store exclusion and a pending renewal request
     *  21–22 pending new request · 23–24 rejected · 25 custom pending · 26 custom resolved · 27 new (family)
     */
    public function memberships(): void
    {
        $plans = ['basic' => $this->plan('demo-hama-plus-basic'), 'gold' => $this->plan('demo-hama-plus-gold'), 'family' => $this->plan('demo-hama-plus-family')];
        $cycle = fn (int $n) => array_values($plans)[$n % 3];
        $day = 24 * 60;

        foreach (range(1, 20) as $n) {
            $user = $this->seeder->customer($n);
            if (PlusMembership::query()->where('user_id', $user->id)->exists()) {
                continue;
            }
            try {
                match (true) {
                    $n === 1 => $this->renewed($user, $plans['gold'], 2, fn ($m) => $this->at(-60, fn () => $this->request($user, PlusRequest::TYPE_CHANGE, $plans['family'], 'هل يمكنني الانتقال إلى خطة العائلة؟ (تجريبي)'))),
                    $n === 2 => $this->renewed($user, $plans['family'], 4),
                    $n === 3 => $this->approve($user, $plans['basic'], -6 * $day, PlusMembership::POLICY_MONTHLY),
                    $n >= 4 && $n <= 6 => $this->renewed($user, $cycle($n)),
                    $n >= 7 && $n <= 9 => $this->approve($user, $cycle($n), -(5 + $n) * $day, PlusMembership::POLICY_MONTHLY),
                    $n === 10 || $n === 11 => $this->custom($user, $cycle($n)),
                    $n === 12 || $n === 13 => $this->approve($user, $cycle($n), -(3 + $n) * $day, PlusMembership::POLICY_ONE_TIME),
                    $n === 14 || $n === 15 => $this->approve($user, $cycle($n), -9 * $day, PlusMembership::POLICY_MONTHLY,
                        fn ($m) => $this->at(-180, fn () => $this->request($user, PlusRequest::TYPE_CANCEL, null, 'سأسافر لمدة شهرين. (تجريبي)'))),
                    $n === 16 || $n === 17 => $this->cancelled($user, $cycle($n)),
                    $n === 18 || $n === 19 => $this->approve($user, $cycle($n), -(45 + $n) * $day, PlusMembership::POLICY_ONE_TIME),
                    default => $this->approve($user, $plans['gold'], -27 * $day, PlusMembership::POLICY_MONTHLY, function ($m) use ($user) {
                        $admin = $this->seeder->context->operator();
                        $this->at(-20 * 24 * 60, fn () => app(PlusService::class)->saveException($m, $this->seeder->orderStores()->first(),
                            ['is_excluded' => true, 'note' => 'Demo: store excluded for this member'], $admin));
                        $this->at(-30, fn () => $this->request($user, PlusRequest::TYPE_RENEW, null, null));
                    }),
                };
                $this->seeder->counts['plus_members'] = ($this->seeder->counts['plus_members'] ?? 0) + 1;
            } catch (Throwable $e) {
                $this->seeder->warnings[] = "PLUS member {$n}: {$e->getMessage()}";
            }
        }

        $admin = $this->seeder->context->operator();
        $plus = app(PlusService::class);
        $requests = [
            21 => fn ($u) => $this->at(-2 * $day, fn () => $this->request($u, PlusRequest::TYPE_NEW, $plans['basic'], 'أرغب بالتوصيل المجاني. (تجريبي)')),
            22 => fn ($u) => $this->at(-200, fn () => $this->request($u, PlusRequest::TYPE_NEW, $plans['gold'], null)),
            23 => fn ($u) => $plus->reject($this->at(-9 * $day, fn () => $this->request($u, PlusRequest::TYPE_NEW, $plans['gold'], null)), $admin, 'Demo: subscription fee not received'),
            24 => fn ($u) => $plus->reject($this->at(-4 * $day, fn () => $this->request($u, PlusRequest::TYPE_NEW, $plans['family'], null)), $admin, 'Demo: incomplete details'),
            25 => fn ($u) => $this->at(-90, fn () => $this->request($u, PlusRequest::TYPE_CUSTOM, null, 'خطة مشتركة لمكتب من 5 أشخاص؟ (تجريبي)')),
            26 => fn ($u) => $plus->resolveCustom($this->at(-15 * $day, fn () => $this->request($u, PlusRequest::TYPE_CUSTOM, null, 'خصم للطلاب؟ (تجريبي)')), $admin, 'Demo: no student plan yet'),
            27 => fn ($u) => $this->at(-30, fn () => $this->request($u, PlusRequest::TYPE_NEW, $plans['family'], null)),
        ];
        foreach ($requests as $n => $make) {
            $user = $this->seeder->customer($n);
            if (! PlusRequest::query()->where('user_id', $user->id)->exists()) {
                try {
                    $this->seeder->context->at($this->seeder->context->anchor(), fn () => $make($user));
                } catch (Throwable $e) {
                    $this->seeder->warnings[] = "PLUS request {$n}: {$e->getMessage()}";
                }
            }
        }

        $this->seeder->context->at($this->seeder->context->anchor(), fn () => app(PlusService::class)->syncCycles());
    }

    /** New membership approved at anchor + $minutes. */
    protected function approve(User $user, PlusPlan $plan, int $minutes, string $policy, ?callable $then = null, ?int $customDays = null): PlusMembership
    {
        $admin = $this->seeder->context->operator();
        $request = $this->at($minutes - 60, fn () => $this->request($user, PlusRequest::TYPE_NEW, $plan, null));
        $this->at($minutes, fn () => app(PlusService::class)->approveNew($request, $admin, $policy, $customDays, note: 'Demo approval'));
        $membership = PlusMembership::query()->where('user_id', $user->id)->firstOrFail();
        if ($then) {
            $then($membership);
        }

        return $membership;
    }

    /** One past cycle and a renewed current one; optional free-delivery override for the current cycle. */
    protected function renewed(User $user, PlusPlan $plan, ?int $freeDeliveries = null, ?callable $then = null): PlusMembership
    {
        $day = 24 * 60;
        $admin = $this->seeder->context->operator();
        $plus = app(PlusService::class);
        $membership = $this->approve($user, $plan, -40 * $day, PlusMembership::POLICY_MONTHLY);
        if ($freeDeliveries !== null) {
            $this->at(-15 * $day, fn () => $plus->setFreeDeliveriesOverride($membership, $freeDeliveries, $admin));
        }
        $renewal = $this->at(-13 * $day, fn () => $this->request($user, PlusRequest::TYPE_RENEW, null, null));
        $this->at(-12 * $day, fn () => $plus->approveRenewal($renewal, $admin, 'Demo: renewal confirmed'));
        $this->at(-10 * $day + 5, fn () => $plus->syncCycles());
        if ($then) {
            $then($membership);
        }

        return $membership;
    }

    protected function custom(User $user, PlusPlan $plan): PlusMembership
    {
        $day = 24 * 60;
        $admin = $this->seeder->context->operator();
        $plus = app(PlusService::class);
        $membership = $this->approve($user, $plan, -46 * $day, PlusMembership::POLICY_CUSTOM, customDays: 20);
        $second = $this->at(-27 * $day, fn () => $this->request($user, PlusRequest::TYPE_RENEW, null, null));
        $this->at(-26 * $day, fn () => $plus->approveRenewal($second, $admin));
        $this->at(-26 * $day + 5, fn () => $plus->syncCycles());
        $third = $this->at(-7 * $day, fn () => $this->request($user, PlusRequest::TYPE_RENEW, null, null));
        $this->at(-6 * $day, fn () => $plus->approveRenewal($third, $admin));
        $this->at(-6 * $day + 5, fn () => $plus->syncCycles());

        return $membership;
    }

    protected function cancelled(User $user, PlusPlan $plan): PlusMembership
    {
        $day = 24 * 60;
        $admin = $this->seeder->context->operator();
        $membership = $this->approve($user, $plan, -61 * $day, PlusMembership::POLICY_ONE_TIME);
        $cancel = $this->at(-40 * $day, fn () => $this->request($user, PlusRequest::TYPE_CANCEL, null, 'لا أرغب بالتجديد. (تجريبي)'));
        $this->at(-39 * $day, fn () => app(PlusService::class)->approveCancellation($cancel, $admin, 'Demo: cancelled at member request'));
        $this->at(-29 * $day, fn () => app(PlusService::class)->syncCycles());

        return $membership;
    }

    protected function request(User $user, string $type, ?PlusPlan $plan, ?string $note): PlusRequest
    {
        return PlusRequest::create([
            'user_id' => $user->id, 'type' => $type, 'requested_plan_id' => $plan?->id,
            'plus_membership_id' => PlusMembership::query()->where('user_id', $user->id)->value('id'),
            'customer_note' => $note, 'source' => 'customer',
        ]);
    }

    protected function at(int $minutes, callable $callback): mixed
    {
        return $this->seeder->context->at(Carbon::instance($this->seeder->context->anchor())->addMinutes($minutes), $callback);
    }

    protected function plan(string $code): PlusPlan
    {
        return PlusPlan::query()->where('code', $code)->firstOrFail();
    }

    /* ------------------------------------------------------------- content */

    /**
     * FAQs (AR/EN, at least 30) and a DRAFT terms page. The terms page is
     * created only when none exists, UNPUBLISHED, titled as a draft: legal
     * text must be reviewed and approved before launch. No contact details
     * are invented: contact questions point to the channels shown in the app.
     */
    public function content(): void
    {
        $faqs = require __DIR__.'/data/content.php';
        foreach ($faqs['faqs'] as $i => [$qAr, $qEn, $aAr, $aEn]) {
            $this->seeder->registry->created('faq:'.($i + 1), fn () => Faq::create([
                'question' => ['ar' => $qAr, 'en' => $qEn], 'answer' => ['ar' => $aAr, 'en' => $aEn],
                'sort_order' => 900 + $i, 'is_published' => true,
            ]));
        }
        $this->seeder->counts['faqs'] = count($faqs['faqs']);

        if (! ContentPage::query()->where('key', ContentPage::TERMS)->exists()) {
            $this->seeder->registry->created('content:terms', fn () => ContentPage::create([
                'key' => ContentPage::TERMS, 'title' => $faqs['terms']['title'], 'body' => $faqs['terms']['body'],
                'is_published' => false, 'version' => 1,
            ]));
            $this->seeder->counts['terms_draft'] = 1;
        } else {
            $this->seeder->warnings[] = 'A terms page already exists: it was left as it is (the draft was not added).';
        }
    }
}
