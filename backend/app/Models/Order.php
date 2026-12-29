<?php

namespace App\Models;

use App\Enums\OrderStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * WAFFRLI (2026-10-31). An order belongs to one branch, is never edited
 * after submission, and keeps snapshots of everything the customer saw.
 * Status changes go exclusively through App\Services\Order\OrderStateMachine.
 */
class Order extends BasePlatformModel
{
    public const TYPE_IMMEDIATE = 'immediate';

    public const TYPE_SCHEDULED = 'scheduled';

    /** 2027-01-02: a driver brings the order, or the customer collects it from the branch. */
    public const METHOD_DELIVERY = 'delivery';

    public const METHOD_PICKUP = 'pickup';

    /** Dispatch (delivery offers, 2026-11-10): an offer is out or being chosen. */
    public const DISPATCH_OFFERING = 'offering';

    /** Dispatch: no eligible driver; waiting in the admin assignment queue. */
    public const DISPATCH_NO_DRIVER = 'no_driver';

    protected $fillable = [
        'order_number' => 'order_number',
        'user_id' => 'user_id',
        'client_request_id' => 'client_request_id',
        'branch_id' => 'branch_id',
        'city_id' => 'city_id',
        'delivery_area_id' => 'delivery_area_id',
        'delivery_fee_rule_id' => 'delivery_fee_rule_id',
        'user_address_id' => 'user_address_id',
        'delivery_address' => 'delivery_address',
        'delivery_lat' => 'delivery_lat',
        'delivery_lng' => 'delivery_lng',
        'delivery_distance_km' => 'delivery_distance_km',
        'distance_method' => 'distance_method',
        'type' => 'type',
        'fulfillment_method' => 'fulfillment_method',
        'scheduled_for' => 'scheduled_for',
        'status' => 'status',
        'base_currency_id' => 'base_currency_id',
        'currency_id' => 'currency_id',
        'exchange_rate' => 'exchange_rate',
        'subtotal' => 'subtotal',
        'offer_discount_total' => 'offer_discount_total',
        'plus_discount_amount' => 'plus_discount_amount',
        'plus_discount_percent' => 'plus_discount_percent',
        'restaurant_discount_percent' => 'restaurant_discount_percent',
        'restaurant_discount_base' => 'restaurant_discount_base',
        'restaurant_discount_amount' => 'restaurant_discount_amount',
        'restaurant_payable_amount' => 'restaurant_payable_amount',
        'platform_retained_discount_amount' => 'platform_retained_discount_amount',
        'platform_subsidy_amount' => 'platform_subsidy_amount',
        'platform_subsidy_reason' => 'platform_subsidy_reason',
        'restaurant_funded_offer_amount' => 'restaurant_funded_offer_amount',
        'platform_funded_offer_amount' => 'platform_funded_offer_amount',
        'restaurant_terms_basis' => 'restaurant_terms_basis',
        'delivery_fee_original' => 'delivery_fee_original',
        'delivery_fee' => 'delivery_fee',
        'plus_delivery_discount_percent' => 'plus_delivery_discount_percent',
        'plus_delivery_discount_amount' => 'plus_delivery_discount_amount',
        'total' => 'total',
        'plus_cycle_id' => 'plus_cycle_id',
        'plus_cycle_discount_id' => 'plus_cycle_discount_id',
        'free_delivery_applied' => 'free_delivery_applied',
        'customer_notes' => 'customer_notes',
    ];

    protected $casts = [
        'status' => OrderStatus::class,
        'delivery_address' => 'array',
        'delivery_lat' => 'decimal:7',
        'delivery_lng' => 'decimal:7',
        'delivery_distance_km' => 'decimal:3',
        'scheduled_for' => 'datetime',
        'urgent_at' => 'datetime',
        'exchange_rate' => 'decimal:12',
        'subtotal' => 'decimal:4',
        'offer_discount_total' => 'decimal:4',
        'plus_discount_amount' => 'decimal:4',
        'plus_discount_percent' => 'decimal:2',
        'restaurant_discount_percent' => 'decimal:4',
        'restaurant_discount_base' => 'decimal:4',
        'restaurant_discount_amount' => 'decimal:4',
        'restaurant_payable_amount' => 'decimal:4',
        'platform_retained_discount_amount' => 'decimal:4',
        'platform_subsidy_amount' => 'decimal:4',
        'restaurant_funded_offer_amount' => 'decimal:4',
        'platform_funded_offer_amount' => 'decimal:4',
        'plus_delivery_discount_percent' => 'decimal:2',
        'plus_delivery_discount_amount' => 'decimal:4',
        'delivery_fee_original' => 'decimal:4',
        'delivery_fee' => 'decimal:4',
        'total' => 'decimal:4',
        'free_delivery_applied' => 'boolean',
        'accepted_at' => 'datetime',
        'assigned_at' => 'datetime',
        'picked_up_at' => 'datetime',
        'driver_arrived_at' => 'datetime',
        'delivered_at' => 'datetime',
        'dispatch_round' => 'integer',
        'dispatch_attempts' => 'integer',
        'no_driver_since' => 'datetime',
        'no_driver_alerted_at' => 'datetime',
    ];

    public function isPickup(): bool
    {
        return $this->fulfillment_method === self::METHOD_PICKUP;
    }

    /** The status in words that fit the order: a collected order was never "delivered". */
    public function statusLabel(?string $locale = null): string
    {
        return $this->isPickup() && $this->status === OrderStatus::Delivered
            ? __('fulfilment.customer_pickup.stages.collected', [], $locale) : __('admin.order_status.'.$this->status->value, [], $locale);
    }

    /** Self-pickup orders only: the code and the handover. */
    public function pickup(): HasOne
    {
        return $this->hasOne(OrderPickup::class);
    }

    public function storeSettlementEntries(): HasMany
    {
        return $this->hasMany(StoreSettlementEntry::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class)->withTrashed();
    }

    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    public function deliveryArea(): BelongsTo
    {
        return $this->belongsTo(DeliveryArea::class);
    }

    public function deliveryFeeRule(): BelongsTo
    {
        return $this->belongsTo(DeliveryFeeRule::class);
    }

    public function address(): BelongsTo
    {
        return $this->belongsTo(UserAddress::class, 'user_address_id')->withTrashed();
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    public function baseCurrency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'base_currency_id');
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class)->withTrashed();
    }

    public function deliveryOffers(): HasMany
    {
        return $this->hasMany(DeliveryOffer::class);
    }

    public function latestDeliveryOffer(): HasOne
    {
        return $this->hasOne(DeliveryOffer::class)->latestOfMany();
    }

    /** The one offer a driver may still answer (unique marker). */
    public function pendingDeliveryOffer(): HasOne
    {
        return $this->hasOne(DeliveryOffer::class, 'pending_order_marker');
    }

    public function assignedViaOffer(): BelongsTo
    {
        return $this->belongsTo(DeliveryOffer::class, 'assigned_via_offer_id');
    }

    public function plusCycle(): BelongsTo
    {
        return $this->belongsTo(PlusCycle::class);
    }

    public function plusCycleDiscount(): BelongsTo
    {
        return $this->belongsTo(PlusCycleDiscount::class);
    }

    public function acceptedBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'accepted_by_admin_id');
    }

    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'assigned_by_admin_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function statusHistories(): HasMany
    {
        return $this->hasMany(OrderStatusHistory::class)->orderBy('id');
    }

    public function cancellationRequests(): HasMany
    {
        return $this->hasMany(OrderCancellationRequest::class)->orderByDesc('id');
    }

    /** Independent post-delivery feedback, one of each per order. */
    public function orderRating(): HasOne
    {
        return $this->hasOne(OrderRating::class);
    }

    /** Filament table-backed relation; UNIQUE(order_id) guarantees at most one row. */
    public function orderRatings(): HasMany
    {
        return $this->hasMany(OrderRating::class);
    }

    public function driverRating(): HasOne
    {
        return $this->hasOne(DriverRating::class);
    }

    /** Filament table-backed relation; UNIQUE(order_id) guarantees at most one row. */
    public function driverRatings(): HasMany
    {
        return $this->hasMany(DriverRating::class);
    }

    public function cancellation(): HasOne
    {
        return $this->hasOne(OrderCancellation::class);
    }

    /** 2026-12-23: the driver's confirmation that the restaurant was paid (internal; never shown to customers). */
    public function restaurantPayment(): HasOne
    {
        return $this->hasOne(OrderRestaurantPayment::class);
    }

    /** Driver phase 7: late restaurant payments stated by drivers (internal). */
    public function restaurantPaymentClaims(): HasMany
    {
        return $this->hasMany(RestaurantPaymentClaim::class);
    }

    /** Driver phase 7.1: did a previous driver already pay the restaurant? (internal) */
    /** Every time the order was given to a driver (append-only trail). */
    public function driverAssignments(): HasMany
    {
        return $this->hasMany(OrderStatusHistory::class)->where('to_status', OrderStatus::Assigned->value)->whereNotNull('driver_id');
    }

    public function restaurantPaymentChecks(): HasMany
    {
        return $this->hasMany(RestaurantPaymentCheck::class);
    }

    /**
     * 2026-12-26 (phase 6): internal store confirmation and preparation (null for orders approved before
     * it existed). Never part of a customer response.
     */
    public function fulfilment(): HasOne
    {
        return $this->hasOne(OrderFulfilment::class);
    }

    public function openIssue(): HasOne
    {
        return $this->hasOne(OrderIssue::class)->whereNotNull('open_order_marker');
    }

    public function operationalAlerts(): HasMany
    {
        return $this->hasMany(OperationalAlert::class);
    }

    /** Pending and not yet reviewed by an administrator (an approved order may still wait for its store). */
    public function scopeAwaitingReview(Builder $query): Builder
    {
        return $query->where($query->qualifyColumn('status'), OrderStatus::Pending->value)->whereDoesntHave('fulfilment');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(OrderPayment::class);
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(OrderRefund::class);
    }

    public function isScheduled(): bool
    {
        return $this->type === self::TYPE_SCHEDULED;
    }
}
