<?php

namespace App\Services\Customer;

use App\Enums\OrderStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Admin;
use App\Models\DeviceToken;
use App\Models\Order;
use App\Models\OrderCancellationRequest;
use App\Models\OrderPayment;
use App\Models\PlusMembership;
use App\Models\PlusRequest;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Audit\AdminAudit;
use App\Support\Auth\AdminPermissions;
use App\Support\Localization\Label;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * WAFFRLI (2026-10-31) — customer account state.
 *
 * - suspend / reactivate: admin only (`customers.suspend`); suspension
 *   revokes all API tokens and device tokens.
 * - requestDeletion: customer flow (future API) — soft delete with a
 *   30-day recovery window.
 * - anonymize: final, irreversible PII removal (CustomerDataEraser), by an
 *   admin or by the scheduled cleanup, which is off until the project owner
 *   approves the retention policy. Refused while ANY blocker
 *   remains (recovery window, open orders, pending cash, open cancellation
 *   requests, or a NON-ZERO wallet balance). There is deliberately no
 *   mechanism here that clears, converts or confiscates wallet funds: how a
 *   remaining balance reaches zero is an unresolved business policy.
 *   Financial records (orders, payments, refunds, ledger) are kept.
 */
class CustomerAccountService
{
    /** Days a closed account can be restored: sets recovery_until and is shown before the deletion (`user.recovery_days`). */
    public const RECOVERY_DAYS = 30;

    public function __construct(protected CustomerDataEraser $eraser) {}

    public function suspend(User $user, Admin $admin, string $reason): User
    {
        $this->authorize($admin, 'customers.suspend');

        return DB::transaction(function () use ($user, $admin, $reason) {
            $user = User::withTrashed()->lockForUpdate()->findOrFail($user->getKey());
            if ($user->anonymized_at) {
                throw new BusinessRuleException(__('admin.errors.customer_anonymized'));
            }

            $user->forceFill([
                'account_status' => User::ACCOUNT_SUSPENDED,
                'suspended_at' => now(),
                'suspended_by_admin_id' => $admin->id,
                'suspension_reason' => $reason,
            ])->save();

            $this->revokeAccess($user);
            AdminAudit::log('customer.suspended', $user, ['reason' => $reason], $admin);

            return $user;
        });
    }

    public function reactivate(User $user, Admin $admin): User
    {
        $this->authorize($admin, 'customers.suspend');

        return DB::transaction(function () use ($user, $admin) {
            $user = User::withTrashed()->lockForUpdate()->findOrFail($user->getKey());
            if ($user->anonymized_at) {
                throw new BusinessRuleException(__('admin.errors.customer_anonymized'));
            }

            $user->forceFill([
                'account_status' => User::ACCOUNT_ACTIVE,
                'suspended_at' => null,
                'suspended_by_admin_id' => null,
                'suspension_reason' => null,
            ])->save();

            AdminAudit::log('customer.reactivated', $user, [], $admin);

            return $user;
        });
    }

    /** Customer-initiated deletion (future customer API). */
    public function requestDeletion(User $user): User
    {
        return DB::transaction(function () use ($user) {
            $user = User::query()->lockForUpdate()->findOrFail($user->getKey());
            $user->forceFill(['recovery_until' => now()->addDays(self::RECOVERY_DAYS)])->save();
            $user->carts()->delete();
            $this->revokeAccess($user);
            $user->delete();

            return $user;
        });
    }

    /** @return list<string> translated reasons; empty when anonymization may proceed. */
    public function anonymizationBlockers(User $user): array
    {
        return array_map(fn (string $code) => Label::text('admin.customers.blockers.'.$code,
            $code === 'recovery_window' ? ['until' => $user->recovery_until->toDateTimeString()] : []), $this->anonymizationBlockerCodes($user));
    }

    /** @return list<string> keys of admin.customers.blockers */
    public function anonymizationBlockerCodes(User $user): array
    {
        $ofUser = fn ($q) => $q->where('user_id', $user->id);

        return array_keys(array_filter([
            'not_deleted' => ! $user->trashed(),
            'already_anonymized' => $user->anonymized_at !== null,
            'recovery_window' => (bool) $user->recovery_until?->isFuture(),
            'open_orders' => Order::query()->where('user_id', $user->id)->whereNotIn('status', [OrderStatus::Delivered->value, OrderStatus::Cancelled->value])->exists(),
            'pending_payments' => OrderPayment::query()->whereHas('order', $ofUser)->where('status', OrderPayment::STATUS_PENDING)->exists(),
            'open_cancellation_requests' => OrderCancellationRequest::query()->whereHas('order', $ofUser)->where('status', OrderCancellationRequest::STATUS_PENDING)->exists(),
            'wallet_balance' => Wallet::query()->where('user_id', $user->id)->where('balance', '>', 0)->exists(),
        ]));
    }

    /** Closed accounts whose recovery window ended at least $delayDays ago and that still hold personal data. */
    public static function expiredAccounts(int $delayDays = 0): Builder
    {
        return User::onlyTrashed()->whereNull('anonymized_at')->whereNotNull('recovery_until')
            ->where('recovery_until', '<=', now()->subDays(max(0, $delayDays)));
    }

    /**
     * Phase 6: one account of the automatic cleanup (waffrli:anonymize-closed-accounts). Recovery locks the
     * same users row, so exactly one of the two wins: a restored account is refused here, an anonymized one
     * can no longer be restored. All or nothing; an interrupted run is simply repeated.
     *
     * @return array{blockers: list<string>, erased: array<string, int>}
     */
    public function anonymizeExpired(int $userId, int $delayDays = 0): array
    {
        return DB::transaction(function () use ($userId, $delayDays) {
            $user = User::withTrashed()->lockForUpdate()->findOrFail($userId);
            $blockers = $this->anonymizationBlockerCodes($user);
            if ($blockers === [] && ! self::expiredAccounts($delayDays)->whereKey($userId)->exists()) {
                $blockers = ['recovery_window'];
            }

            return ['blockers' => $blockers, 'erased' => $blockers === [] ? $this->erase($user, null) : []];
        }, 3);
    }

    public function anonymize(User $user, Admin $admin): User
    {
        $this->authorize($admin, 'customers.anonymize');

        return DB::transaction(function () use ($user, $admin) {
            $user = User::withTrashed()->lockForUpdate()->findOrFail($user->getKey());
            $blockers = $this->anonymizationBlockers($user);
            if ($blockers !== []) {
                throw new BusinessRuleException(implode(__('messages.sentence_separator'), $blockers));
            }

            $this->erase($user, $admin);

            return $user;
        });
    }

    /** Closes what is still open, then removes the personal data. Caller: transaction + users row lock. */
    protected function erase(User $user, ?Admin $admin): array
    {
        PlusRequest::query()->where('user_id', $user->id)->where('status', PlusRequest::STATUS_PENDING)
            ->update(['status' => PlusRequest::STATUS_WITHDRAWN, 'reviewed_at' => now()]);
        PlusMembership::query()->where('user_id', $user->id)->where('status', '!=', PlusMembership::STATUS_ENDED)
            ->update(['status' => PlusMembership::STATUS_ENDED, 'ended_at' => now()]);
        $erased = $this->eraser->erase($user);
        // Counts only: the audit entry must not bring back what was just removed.
        AdminAudit::log('customer.anonymized', $user, ['automatic' => $admin === null, 'erased' => array_sum($erased)], $admin);

        return $erased;
    }

    protected function revokeAccess(User $user): void
    {
        $user->tokens()->delete();
        DeviceToken::query()->where('tokenable_type', $user->getMorphClass())->where('tokenable_id', $user->id)
            ->update(['is_active' => false, 'revoked_at' => now()]);
    }

    protected function authorize(Admin $admin, string $permission): void
    {
        if (! AdminPermissions::allows($admin, $permission)) {
            throw new BusinessRuleException(__('admin.errors.forbidden'), 403);
        }
    }
}
