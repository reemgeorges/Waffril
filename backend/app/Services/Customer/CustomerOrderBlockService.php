<?php

namespace App\Services\Customer;

use App\Exceptions\BusinessRuleException;
use App\Models\Admin;
use App\Models\CustomerOrderBlock;
use App\Models\User;
use App\Services\Audit\AdminAudit;
use App\Support\Phone\PhoneNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * WAFFRLI (2026-12-20) — blocking customers from placing orders.
 *
 * - A block targets a canonical phone (+9639XXXXXXXX) and, when an account
 *   exists, that account. A customer is blocked when an ACTIVE block names
 *   their account OR their phone, so formatting tricks ("09…", "00963…")
 *   and re-creating the account after deleting it do not escape it.
 * - Only new orders are refused (CheckoutService::placeOrder, the single
 *   order-creation path for the app, the website and its BFF). Existing
 *   orders are not cancelled; login, order history and tracking keep working.
 * - Every block/unblock is audited; rows are never deleted (history).
 */
class CustomerOrderBlockService
{
    public static function canonical(?string $phone): ?string
    {
        if ($phone === null || trim($phone) === '') {
            return null;
        }

        return PhoneNumber::syrianMobile($phone) ?? PhoneNumber::normalize($phone);
    }

    public function activeFor(User $user): ?CustomerOrderBlock
    {
        $phone = self::canonical($user->phone);

        return CustomerOrderBlock::query()->active()
            ->where(fn ($q) => $q->where('user_id', $user->id)->when($phone !== null, fn ($w) => $w->orWhere('phone', $phone)))
            ->orderByDesc('id')->first();
    }

    /** Subquery "1 when this users row is blocked" (admin tables / filters). */
    public static function blockedSubquery(): Builder
    {
        return CustomerOrderBlock::query()->selectRaw('1')->whereNull('customer_order_blocks.unblocked_at')
            ->where(fn ($w) => $w->whereColumn('customer_order_blocks.user_id', 'users.id')->orWhereColumn('customer_order_blocks.phone', 'users.phone'))
            ->limit(1);
    }

    public function isBlocked(User $user): bool
    {
        return $this->activeFor($user) !== null;
    }

    public function activeForPhone(string $phone): ?CustomerOrderBlock
    {
        $canonical = self::canonical($phone);

        return $canonical === null ? null : CustomerOrderBlock::query()->active()->where('phone', $canonical)->orderByDesc('id')->first();
    }

    /** Refuses a new order for a blocked customer (403, localized). */
    public function assertMayOrder(User $user): void
    {
        if ($this->isBlocked($user)) {
            throw new BusinessRuleException(__('messages.customer.ordering_blocked'), 403, errorCode: 'ordering_blocked');
        }
    }

    public function blockUser(User $user, string $reason, ?Admin $admin): CustomerOrderBlock
    {
        $phone = self::canonical($user->phone);
        if ($phone === null) {
            throw new BusinessRuleException(__('admin.order_blocks.no_phone'), 422);
        }

        return $this->block($phone, $reason, $admin, $user);
    }

    public function blockPhone(string $phone, string $reason, ?Admin $admin): CustomerOrderBlock
    {
        // Only Syrian mobiles can log in (2026-12-20), so only they are blockable by number.
        $canonical = PhoneNumber::syrianMobile($phone);
        if ($canonical === null) {
            throw new BusinessRuleException(__('messages.customer.syrian_mobile_only'), 422);
        }

        return $this->block($canonical, $reason, $admin, User::withTrashed()->where('phone', $canonical)->first());
    }

    protected function block(string $phone, string $reason, ?Admin $admin, ?User $user): CustomerOrderBlock
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new BusinessRuleException(__('admin.order_blocks.reason_required'), 422);
        }

        return DB::transaction(function () use ($phone, $reason, $admin, $user) {
            // Serialize concurrent blocks of the same phone (one active block per phone).
            if ($user !== null) {
                User::withTrashed()->whereKey($user->id)->lockForUpdate()->first();
            }
            $existing = CustomerOrderBlock::query()->active()->where('phone', $phone)->lockForUpdate()->first();
            if ($existing !== null) {
                return $existing;
            }
            $block = CustomerOrderBlock::create([
                'phone' => $phone, 'user_id' => $user?->id, 'reason' => $reason,
                'blocked_by_admin_id' => $admin?->id, 'blocked_at' => now(),
            ]);
            AdminAudit::log('customer.ordering_blocked', $user ?? $block, ['block_id' => $block->id, 'reason' => $reason], $admin);

            return $block;
        });
    }

    public function unblock(CustomerOrderBlock $block, ?Admin $admin, ?string $note = null): CustomerOrderBlock
    {
        return DB::transaction(function () use ($block, $admin, $note) {
            $locked = CustomerOrderBlock::query()->whereKey($block->id)->lockForUpdate()->firstOrFail();
            if (! $locked->isActive()) {
                return $locked;
            }
            $locked->forceFill([
                'unblocked_at' => now(), 'unblocked_by_admin_id' => $admin?->id,
                'unblock_reason' => $note !== null && trim($note) !== '' ? trim($note) : null,
            ])->save();
            AdminAudit::log('customer.ordering_unblocked', $locked->user ?? $locked, ['block_id' => $locked->id, 'note' => $locked->unblock_reason], $admin);

            return $locked;
        });
    }

    /** Lifts every active block on this customer (account or phone). */
    public function unblockUser(User $user, ?Admin $admin, ?string $note = null): int
    {
        $phone = self::canonical($user->phone);
        $blocks = CustomerOrderBlock::query()->active()
            ->where(fn ($q) => $q->where('user_id', $user->id)->when($phone !== null, fn ($w) => $w->orWhere('phone', $phone)))->get();
        foreach ($blocks as $block) {
            $this->unblock($block, $admin, $note);
        }

        return $blocks->count();
    }
}
