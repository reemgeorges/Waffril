<?php

namespace App\Models;

use App\Support\StoreApp\StorePermissions;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * WAFFRLI (2026-12-26, phase 6) — an employee account of the Store
 * Application: its own authentication domain (guard `store`), one store and
 * a branch scope. Provisioned by administrators only
 * (App\Services\StoreApp\StoreAccountService); the password is hashed and a
 * temporary one must be changed at the first login.
 */
class StoreAccount extends BaseAuthModel implements HasLocalePreference
{
    public const ROLE_MANAGER = 'manager';

    public const ROLE_EMPLOYEE = 'employee';

    public const ROLES = [self::ROLE_MANAGER, self::ROLE_EMPLOYEE];

    protected $fillable = ['name', 'role', 'language', 'all_branches', 'permissions', 'notification_preferences'];

    protected $hidden = ['password', 'provision_key'];

    protected $search = ['username', 'name'];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'must_change_password' => 'boolean',
            'all_branches' => 'boolean',
            'is_active' => 'boolean',
            'permissions' => 'array',
            'notification_preferences' => 'array',
            'password_changed_at' => 'datetime',
            'credentials_issued_at' => 'datetime',
            'suspended_at' => 'datetime',
            'last_login_at' => 'datetime',
            'last_activity_at' => 'datetime',
        ];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class)->withTrashed();
    }

    /** Explicit scope; ignored while `all_branches` is on. */
    public function branches(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'store_account_branches')->withTimestamps();
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'created_by_admin_id')->withTrashed();
    }

    public function isManager(): bool
    {
        return $this->role === self::ROLE_MANAGER;
    }

    public function isUsable(): bool
    {
        return $this->is_active && $this->suspended_at === null && ! $this->trashed();
    }

    /** Granted to the account and allowed by the platform policies (StorePermissions). */
    public function mayDo(string $permission): bool
    {
        return in_array($permission, StorePermissions::of($this), true);
    }

    /** Accounts that can sign in and act. */
    public function scopeUsable(Builder $query): Builder
    {
        return $query->where('store_accounts.is_active', true)->whereNull('store_accounts.suspended_at');
    }

    /** Accounts whose scope covers the branch (same store, and all branches or this one). */
    public function scopeCoveringBranch(Builder $query, int $storeId, int $branchId): Builder
    {
        return $query->where('store_accounts.store_id', $storeId)->where(fn (Builder $q) => $q
            ->where('store_accounts.all_branches', true)
            ->orWhereHas('branches', fn (Builder $b) => $b->whereKey($branchId)));
    }

    public function receivesBroadcastNotificationsOn(): string
    {
        return 'store-account.'.$this->getKey();
    }

    public function preferredLocale(): string
    {
        return in_array($this->language, ['ar', 'en'], true) ? $this->language : config('app.locale');
    }
}
