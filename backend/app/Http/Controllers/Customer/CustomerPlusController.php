<?php

namespace App\Http\Controllers\Customer;

use App\Events\Plus\PlusRequestSubmitted;
use App\Exceptions\BusinessRuleException;
use App\Models\PlusCycle;
use App\Models\PlusMembership;
use App\Models\PlusPlan;
use App\Models\PlusRequest;
use App\Services\Currency\CurrencyPolicy;
use App\Services\Customer\CustomerCatalogService;
use App\Services\Plus\PlusService;
use App\Support\Demo\DemoData;
use App\Support\Localization\Label;
use App\Support\Settings\PlatformSettings;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * WAFFRLI customer API (2026-11-03) — WAFFRLI PLUS for customers: plans,
 * membership with the ACTIVE CYCLE SNAPSHOT (benefits as approved), free
 * deliveries left, requests. Every cycle needs admin approval; payment of
 * the subscription happens outside the app.
 */
class CustomerPlusController extends CustomerController
{
    public function plans(Request $request)
    {
        // Demo isolation (2026-12-06): demo plans for demo customers only.
        return $this->respond(fn () => ['program' => self::program(), 'plans' => DemoData::plansFor(PlusPlan::query(), $this->customer($request))->where('is_active', true)->with('storeDiscounts.store')->orderBy('sort_order')->get()->map(fn ($p) => [
            'id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'description' => $p->description,
            // What a newly confirmed cycle receives (platform setting since 2026-11-12).
            'duration_days' => $p->default_duration_days, 'free_deliveries_per_cycle' => $p->free_deliveries_override ?? PlusService::freeDeliveriesLimit(),
            'delivery_discount_percent' => PlusService::deliveryDiscountPercent($p),
            'display_price' => CurrencyPolicy::operationalAmount($p->display_price),
            'currency' => CurrencyPolicy::displayCurrency(null)?->code,
            'store_benefits' => $p->storeDiscounts->where('is_active', true)->map(fn ($d) => [
                'store' => ['id' => $d->store->id, 'name' => $d->store->name], 'discount_type' => $d->discount_type,
                'discount_value' => $d->discount_type === 'percent' ? (string) $d->discount_value : CurrencyPolicy::operationalAmount($d->discount_value), 'max_discount' => CurrencyPolicy::operationalAmount($d->max_discount_amount),
                'min_order' => CurrencyPolicy::operationalAmount($d->min_order_amount),
            ])->values(),
        ])->values()]);
    }

    /**
     * The PLUS offer as configured by the admins: benefits for new cycles and
     * how to subscribe. Subscribing = messaging the admins on WhatsApp (paid
     * off-platform); it never activates anything — an admin confirms the cycle.
     *
     * @return array<string, mixed>
     */
    public static function program(): array
    {
        $whatsapp = PlatformSettings::get('plus.subscription_whatsapp');
        $message = (string) (PlatformSettings::get('plus.subscription_message') ?: PlatformSettings::definitions()['plus.subscription_message']['default']);
        $number = is_string($whatsapp) && preg_match('/^\+[1-9]\d{6,14}$/', $whatsapp) ? $whatsapp : null;

        return [
            'free_deliveries_per_cycle' => PlusService::freeDeliveriesLimit(),
            'delivery_discount_percent' => PlusService::deliveryDiscountPercent(),
            'subscription' => [
                'whatsapp_number' => $number,
                'message' => $message,
                // wa.me wants digits only; null when no number is configured.
                'whatsapp_url' => $number ? 'https://wa.me/'.ltrim($number, '+').'?text='.rawurlencode($message) : null,
            ],
        ];
    }

    public function membership(Request $request)
    {
        return $this->respond(function () use ($request) {
            $user = $this->customer($request);
            $m = PlusMembership::query()->where('user_id', $user->id)->with(['plan', 'nextPlan', 'validCycle'])->withExists('expiredCycles')->first();
            if (! $m) {
                return ['membership' => null];
            }
            $cycles = PlusCycle::query()->where('plus_membership_id', $m->id)->with('discounts.store')->orderBy('cycle_number')->get();
            $cycle = fn ($c) => $c ? [
                'id' => $c->id, 'number' => $c->cycle_number, 'status' => $c->display_status, 'status_label' => Label::of('plus_cycle', $c->display_status),
                'plan_name' => $c->plan_name, 'plan_label' => is_array($c->plan_name) ? ($c->plan_name[app()->getLocale()] ?? collect($c->plan_name)->filter()->first()) : $c->plan_name,
                'starts_at' => $c->starts_at->toIso8601String(), 'ends_at' => $c->ends_at->toIso8601String(),
                'free_deliveries_total' => $c->free_deliveries_total, 'free_deliveries_used' => $c->free_deliveries_used,
                'free_deliveries_remaining' => max(0, $c->free_deliveries_total - $c->free_deliveries_used),
                'delivery_discount_percent' => PlusService::cycleDeliveryDiscountPercent($c) + 0,
                'store_discounts' => $c->discounts->map(fn ($d) => [
                    'store' => ['id' => $d->store->id, 'name' => $d->store->name], 'discount_type' => $d->discount_type,
                    'discount_value' => $d->discount_type === 'percent' ? (string) $d->op_discount_value : CurrencyPolicy::operationalAmount($d->op_discount_value, $d->op_currency_id), 'max_discount' => CurrencyPolicy::operationalAmount($d->op_max_discount_amount, $d->op_currency_id),
                    'min_order' => CurrencyPolicy::operationalAmount($d->op_min_order_amount, $d->op_currency_id),
                ])->values(),
            ] : null;

            return ['membership' => [
                'status' => $m->effective_status, 'status_label' => Label::of('plus_membership', $m->effective_status),
                'membership_status' => $m->status, 'has_active_cycle' => $cycles->contains(fn (PlusCycle $c) => $c->isCurrentlyValid()), 'plan' => ['id' => $m->plan?->id, 'name' => $m->plan?->name],
                'next_plan' => $m->nextPlan ? ['id' => $m->nextPlan->id, 'name' => $m->nextPlan->name] : null,
                'renewal_policy' => $m->renewal_policy, 'renewal_policy_label' => Label::of('plus_policy', $m->renewal_policy), 'custom_duration_days' => $m->custom_duration_days,
                'cancelled_at' => $m->cancelled_at?->toIso8601String(),
                'current_cycle' => $cycle($cycles->first(fn (PlusCycle $c) => $c->isCurrentlyValid())),
                'next_cycle' => $cycle($cycles->first(fn (PlusCycle $c) => $c->display_status === PlusCycle::STATUS_SCHEDULED)),
                'past_cycles' => $cycles->filter(fn (PlusCycle $c) => in_array($c->display_status, [PlusCycle::STATUS_EXPIRED, PlusCycle::STATUS_CANCELLED], true))->map(fn ($c) => ['number' => $c->cycle_number, 'status' => $c->display_status, 'status_label' => Label::of('plus_cycle', $c->display_status), 'starts_at' => $c->starts_at->toIso8601String(), 'ends_at' => $c->ends_at->toIso8601String()])->values(),
            ]];
        });
    }

    /** The discount the active cycle gives at a branch's store (if any), and free deliveries left. */
    public function eligibleDiscounts(Request $request)
    {
        return $this->respond(function () use ($request) {
            $user = $this->customer($request);
            $cycle = PlusCycle::query()->where('user_id', $user->id)->where('status', PlusCycle::STATUS_ACTIVE)->where('starts_at', '<=', now())->where('ends_at', '>', now())->with('discounts.store')->first();
            $branch = $request->query('branch_id') ? app(CustomerCatalogService::class)->branchInCity($user, $request->query('branch_id')) : null;
            $discounts = $cycle ? $cycle->discounts->when($branch, fn ($c) => $c->where('store_id', $branch->store_id)) : collect();

            return [
                'has_active_cycle' => (bool) $cycle,
                'free_deliveries_remaining' => $cycle ? max(0, $cycle->free_deliveries_total - $cycle->free_deliveries_used) : 0,
                'discounts' => $discounts->map(fn ($d) => ['store' => ['id' => $d->store->id, 'name' => $d->store->name], 'discount_type' => $d->discount_type, 'discount_value' => $d->discount_type === 'percent' ? (string) $d->op_discount_value : CurrencyPolicy::operationalAmount($d->op_discount_value, $d->op_currency_id), 'max_discount' => CurrencyPolicy::operationalAmount($d->op_max_discount_amount, $d->op_currency_id), 'min_order' => CurrencyPolicy::operationalAmount($d->op_min_order_amount, $d->op_currency_id)])->values(),
                'note' => __('messages.customer.plus_priority_note'),
            ];
        });
    }

    public function requests(Request $request)
    {
        return $this->respond(fn () => ['requests' => PlusRequest::query()->where('user_id', $this->customer($request)->id)->with('requestedPlan')->orderByDesc('id')->get()->map(fn ($r) => [
            'id' => $r->id, 'type' => $r->type, 'type_label' => Label::of('plus_request_type', $r->type),
            'status' => $r->status, 'status_label' => Label::of('request_status', $r->status),
            'source' => $r->source, 'source_label' => Label::of('plus_request_source', $r->source),
            'plan' => $r->requestedPlan ? ['id' => $r->requestedPlan->id, 'name' => $r->requestedPlan->name] : null,
            'note' => $r->customer_note, 'admin_note' => $r->admin_note,
            'created_at' => $r->created_at?->toIso8601String(), 'reviewed_at' => $r->reviewed_at?->toIso8601String(),
        ])->values()]);
    }

    public function submit(Request $request)
    {
        return $this->respond(function () use ($request) {
            $data = $request->validate([
                'type' => ['required', 'in:new,renew,change,cancel,custom'],
                'plan_id' => ['nullable', 'integer'],
                'note' => ['nullable', 'required_if:type,custom', 'string', 'max:500'],
            ]);
            $user = $this->customer($request);
            $membership = PlusMembership::query()->where('user_id', $user->id)->first();
            $active = $membership && $membership->status === PlusMembership::STATUS_ACTIVE;
            $plan = isset($data['plan_id']) ? DemoData::plansFor(PlusPlan::query(), $user)->whereKey($data['plan_id'])->where('is_active', true)->first() : null;

            $valid = match ($data['type']) {
                'new' => ! $active && $plan !== null,
                'renew', 'cancel' => $active,
                'change' => $active && $plan !== null && $plan->id !== $membership->plus_plan_id,
                'custom' => true,
            };
            if (! $valid) {
                throw new BusinessRuleException(__('messages.customer.plus_request_invalid'), 422);
            }

            try {
                $plusRequest = DB::transaction(fn () => PlusRequest::create([
                    'user_id' => $user->id, 'plus_membership_id' => $membership?->id, 'type' => $data['type'],
                    'requested_plan_id' => in_array($data['type'], ['new', 'change'], true) ? $plan->id : null,
                    'customer_note' => $data['note'] ?? null, 'source' => 'customer',
                ]));
            } catch (QueryException) {
                throw new BusinessRuleException(__('messages.customer.plus_request_pending_exists'), 409);
            }
            DB::afterCommit(fn () => event(new PlusRequestSubmitted($plusRequest->id)));

            return ['message' => __('messages.customer.plus_request_sent'), 'request' => ['id' => $plusRequest->id, 'type' => $plusRequest->type, 'status' => $plusRequest->fresh()->status]];
        });
    }
}
