<?php

namespace App\Services\StoreApp;

use App\Exceptions\BusinessRuleException;
use App\Models\Admin;
use App\Models\Branch;
use App\Models\DeviceToken;
use App\Models\Store;
use App\Models\StoreAccount;
use App\Services\Audit\AdminAudit;
use App\Services\Fulfilment\FulfilmentMonitor;
use App\Services\Realtime\Realtime;
use App\Support\Auth\AdminPermissions;
use App\Support\StoreApp\StorePermissions;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * WAFFRLI (2026-12-26, phase 6) — administrators' side of store accounts:
 * activation of the application, provisioning, scope, suspension, password
 * resets and sessions. Requires `store_app.manage`; every change is audited
 * without credentials.
 */
class StoreAccountService
{
    public const PASSWORD_MIN = 10;

    /** No 0/O/1/l/I: the password is typed from paper. */
    private const PASSWORD_SETS = ['ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghijkmnpqrstuvwxyz', '23456789'];

    public function __construct(protected StoreCredentialsPdf $pdf) {}

    protected function authorize(Admin $admin): void
    {
        if (! AdminPermissions::allows($admin, 'store_app.manage')) {
            throw new BusinessRuleException(__('admin.errors.forbidden'), 403);
        }
    }

    /* ------------------------------------------------------------------
     * Activation.
     * ------------------------------------------------------------------ */

    /**
     * The store's master switch, and optionally its branches in one step.
     * Orders in progress keep the mode they were approved with; those the
     * store can no longer handle raise an alert (takeover is explicit).
     *
     * @param  array<int, bool>  $branches  branch id => enabled
     */
    public function configure(Store $store, bool $enabled, array $branches, ?int $defaultMinutes, Admin $admin): Store
    {
        $this->authorize($admin);

        $store = DB::transaction(function () use ($store, $enabled, $branches, $defaultMinutes, $admin) {
            $store = Store::query()->lockForUpdate()->findOrFail($store->getKey());
            $store->forceFill(['store_app_enabled' => $enabled, 'default_preparation_minutes' => $defaultMinutes])->save();
            $changed = $store->wasChanged(['store_app_enabled', 'default_preparation_minutes'])
                ? ['store_app_enabled' => $enabled, 'default_preparation_minutes' => $defaultMinutes] : [];
            foreach (Branch::query()->where('store_id', $store->id)->whereIn('id', array_keys($branches))->lockForUpdate()->get() as $branch) {
                if ((bool) $branch->store_app_enabled !== (bool) $branches[$branch->id]) {
                    $branch->forceFill(['store_app_enabled' => (bool) $branches[$branch->id]])->save();
                    $changed['branches'][$branch->id] = (bool) $branches[$branch->id];
                }
            }
            if ($changed !== []) {
                AdminAudit::log('store_app.configured', $store, $changed, $admin);
            }

            return $store;
        });
        app(FulfilmentMonitor::class)->accessChanged((int) $store->id);

        return $store;
    }

    /* ------------------------------------------------------------------
     * Provisioning.
     * ------------------------------------------------------------------ */

    /**
     * Creates the account and its credentials sheet together: when the PDF
     * cannot be rendered nothing is created. A retry with the same
     * $provisionKey returns the existing account without credentials (a lost
     * sheet is replaced by resetPassword()).
     *
     * @param  array{name: string, role: string, all_branches?: bool, branch_ids?: array<int>, username?: ?string, language?: ?string, permissions?: ?array<string>, pdf_language?: ?string}  $data
     */
    public function provision(Store $store, array $data, Admin $admin, string $provisionKey): ProvisionedCredentials
    {
        $this->authorize($admin);
        $existing = $this->byProvisionKey($provisionKey, $store);
        if ($existing !== null) {
            return new ProvisionedCredentials($existing, null, null, created: false);
        }

        $data = $this->validated($store, $data);
        $password = self::temporaryPassword();

        try {
            return DB::transaction(function () use ($store, $data, $admin, $provisionKey, $password) {
                $account = new StoreAccount;
                $account->forceFill([
                    'store_id' => $store->id,
                    'username' => $data['username'] ?? $this->generateUsername($store),
                    'name' => $data['name'],
                    'role' => $data['role'],
                    'language' => $data['language'],
                    'all_branches' => $data['all_branches'],
                    'permissions' => $data['permissions'],
                    'password' => $password,
                    'must_change_password' => true,
                    'credentials_issued_at' => now(),
                    'provision_key' => $provisionKey,
                    'created_by_admin_id' => $admin->id,
                ])->save();
                $account->branches()->sync($data['all_branches'] ? [] : $data['branch_ids']);
                AdminAudit::log('store_account.created', $account, $this->auditScope($account, $data), $admin);

                return new ProvisionedCredentials($account, $password, $this->renderPdf($account, $password, $data['pdf_language']));
            });
        } catch (UniqueConstraintViolationException $e) {
            // Two identical requests at once: the second one finds the first one's account.
            $existing = $this->byProvisionKey($provisionKey, $store);
            if ($existing !== null) {
                return new ProvisionedCredentials($existing, null, null, created: false);
            }
            throw new BusinessRuleException(__('fulfilment.errors.username_taken'), 422, errorCode: 'username_taken');
        }
    }

    private function byProvisionKey(string $key, Store $store): ?StoreAccount
    {
        return StoreAccount::query()->withTrashed()->where('provision_key', $key)->where('store_id', $store->id)->first();
    }

    /** New name, role, language, scope or permissions; a reduced scope applies to the next request. */
    public function update(StoreAccount $account, array $data, Admin $admin): StoreAccount
    {
        $this->authorize($admin);
        $data = $this->validated($account->store, $data + ['username' => $account->username], $account);

        $account = DB::transaction(function () use ($account, $data, $admin) {
            $account = StoreAccount::query()->lockForUpdate()->findOrFail($account->getKey());
            $account->forceFill([
                'name' => $data['name'], 'role' => $data['role'], 'language' => $data['language'],
                'all_branches' => $data['all_branches'], 'permissions' => $data['permissions'],
            ])->save();
            $account->branches()->sync($data['all_branches'] ? [] : $data['branch_ids']);
            AdminAudit::log('store_account.updated', $account, $this->auditScope($account, $data), $admin);

            return $account;
        });
        app(FulfilmentMonitor::class)->accessChanged((int) $account->store_id);
        Realtime::storeAccount($account, 'account_changed');

        return $account;
    }

    /**
     * New temporary password and sheet; every session and device is revoked
     * and the password must be changed at the next login. Also the recovery
     * path when the first sheet was lost.
     */
    public function resetPassword(StoreAccount $account, Admin $admin, ?string $pdfLanguage = null): ProvisionedCredentials
    {
        $this->authorize($admin);
        $password = self::temporaryPassword();

        return DB::transaction(function () use ($account, $admin, $password, $pdfLanguage) {
            $account = StoreAccount::query()->lockForUpdate()->findOrFail($account->getKey());
            $account->forceFill(['password' => $password, 'must_change_password' => true, 'credentials_issued_at' => now()])->save();
            $this->revokeAccess($account);
            AdminAudit::log('store_account.password_reset', $account, ['username' => $account->username], $admin);

            return new ProvisionedCredentials($account, $password, $this->renderPdf($account, $password, $pdfLanguage ?? $account->language));
        });
    }

    /* ------------------------------------------------------------------
     * Status and sessions.
     * ------------------------------------------------------------------ */

    public function suspend(StoreAccount $account, string $reason, Admin $admin): StoreAccount
    {
        $this->authorize($admin);
        $reason = trim($reason);
        if (mb_strlen($reason) < 3) {
            throw new BusinessRuleException(__('fulfilment.errors.reason_required'), 422, errorCode: 'reason_required');
        }

        $account = DB::transaction(function () use ($account, $reason, $admin) {
            $account = StoreAccount::query()->lockForUpdate()->findOrFail($account->getKey());
            $account->forceFill(['suspended_at' => $account->suspended_at ?? now(), 'suspended_reason' => mb_substr($reason, 0, 500)])->save();
            $this->revokeAccess($account);
            AdminAudit::log('store_account.suspended', $account, ['username' => $account->username, 'reason' => mb_substr($reason, 0, 500)], $admin);

            return $account;
        });
        app(FulfilmentMonitor::class)->accessChanged((int) $account->store_id);

        return $account;
    }

    public function reactivate(StoreAccount $account, Admin $admin): StoreAccount
    {
        $this->authorize($admin);
        $account = DB::transaction(function () use ($account, $admin) {
            $account = StoreAccount::query()->lockForUpdate()->findOrFail($account->getKey());
            $account->forceFill(['is_active' => true, 'suspended_at' => null, 'suspended_reason' => null])->save();
            AdminAudit::log('store_account.activated', $account, ['username' => $account->username], $admin);

            return $account;
        });
        app(FulfilmentMonitor::class)->accessChanged((int) $account->store_id);

        return $account;
    }

    /** Permanent deactivation of an account no longer in use (kept for the audit trail; its username stays taken). */
    public function deactivate(StoreAccount $account, Admin $admin): StoreAccount
    {
        $this->authorize($admin);
        $account = DB::transaction(function () use ($account, $admin) {
            $account = StoreAccount::query()->lockForUpdate()->findOrFail($account->getKey());
            $account->forceFill(['is_active' => false])->save();
            $this->revokeAccess($account);
            AdminAudit::log('store_account.deactivated', $account, ['username' => $account->username], $admin);

            return $account;
        });
        app(FulfilmentMonitor::class)->accessChanged((int) $account->store_id);

        return $account;
    }

    /** Signs the account out everywhere (or one session). */
    public function revokeSessions(StoreAccount $account, Admin $admin, ?int $tokenId = null): int
    {
        $this->authorize($admin);

        return DB::transaction(function () use ($account, $admin, $tokenId) {
            $count = $tokenId === null ? $this->revokeAccess($account) : (int) $account->tokens()->whereKey($tokenId)->delete();
            AdminAudit::log('store_account.sessions_revoked', $account, ['username' => $account->username, 'sessions' => $count], $admin);

            return $count;
        });
    }

    /** Deletes the tokens and stops push to its devices (in the caller's transaction). */
    protected function revokeAccess(StoreAccount $account): int
    {
        $count = (int) $account->tokens()->delete();
        DeviceToken::query()->where('tokenable_type', $account->getMorphClass())->where('tokenable_id', $account->id)
            ->where('is_active', true)->update(['is_active' => false, 'revoked_at' => now()]);
        Realtime::storeAccount($account, 'session_revoked');

        return $count;
    }

    /* ------------------------------------------------------------------
     * Helpers.
     * ------------------------------------------------------------------ */

    /** @return array{name: string, role: string, all_branches: bool, branch_ids: list<int>, username: ?string, language: string, permissions: ?array<string>, pdf_language: string} */
    protected function validated(Store $store, array $data, ?StoreAccount $account = null): array
    {
        $name = trim((string) ($data['name'] ?? ''));
        $role = (string) ($data['role'] ?? '');
        $language = in_array($data['language'] ?? null, ['ar', 'en'], true) ? $data['language'] : 'ar';
        $all = (bool) ($data['all_branches'] ?? false);
        $ids = array_values(array_unique(array_map('intval', (array) ($data['branch_ids'] ?? []))));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120 || ! in_array($role, StoreAccount::ROLES, true)) {
            throw new BusinessRuleException(__('fulfilment.errors.account_invalid'), 422, errorCode: 'account_invalid');
        }
        // Employees always have an explicit scope; only managers may cover future branches.
        if ($all && $role !== StoreAccount::ROLE_MANAGER) {
            throw new BusinessRuleException(__('fulfilment.errors.employee_needs_branches'), 422, errorCode: 'branches_required');
        }
        if (! $all) {
            if ($ids === []) {
                throw new BusinessRuleException(__('fulfilment.errors.branches_required'), 422, errorCode: 'branches_required');
            }
            // Never a branch of another store.
            if (Branch::query()->where('store_id', $store->id)->whereIn('id', $ids)->count() !== count($ids)) {
                throw new BusinessRuleException(__('fulfilment.errors.branch_not_in_store'), 422, errorCode: 'branch_not_in_store');
            }
        }
        $username = filled($data['username'] ?? null) ? mb_strtolower(trim((string) $data['username'])) : null;
        if ($account === null && $username !== null) {
            if (! preg_match('/^[a-z0-9][a-z0-9._-]{3,39}$/', $username)) {
                throw new BusinessRuleException(__('fulfilment.errors.username_invalid'), 422, errorCode: 'username_invalid');
            }
            if (StoreAccount::query()->withTrashed()->where('username', $username)->exists()) {
                throw new BusinessRuleException(__('fulfilment.errors.username_taken'), 422, errorCode: 'username_taken');
            }
        }
        $permissions = null;
        if (isset($data['permissions']) && is_array($data['permissions'])) {
            $permissions = array_values(array_intersect(StorePermissions::all(), $data['permissions']));
            $permissions = count($permissions) === count(StorePermissions::all()) ? null : $permissions;
        }

        return [
            'name' => $name, 'role' => $role, 'language' => $language, 'all_branches' => $all, 'branch_ids' => $all ? [] : $ids,
            'username' => $username, 'permissions' => $permissions,
            'pdf_language' => in_array($data['pdf_language'] ?? null, ['ar', 'en'], true) ? $data['pdf_language'] : $language,
        ];
    }

    private function auditScope(StoreAccount $account, array $data): array
    {
        return [
            'username' => $account->username, 'role' => $data['role'], 'all_branches' => $data['all_branches'],
            'branch_ids' => $data['branch_ids'], 'permissions' => $data['permissions'],
        ];
    }

    private function renderPdf(StoreAccount $account, #[\SensitiveParameter] string $password, string $locale): string
    {
        $store = $account->store()->first();
        $branches = Branch::query()->where('store_id', $account->store_id)
            ->unless($account->all_branches, fn ($q) => $q->whereIn('id', $account->branches()->select('branches.id')))
            ->orderBy('id')->limit(30)->get()->map(fn (Branch $b) => (string) $b->getTranslation('name', $locale))->all();

        return $this->pdf->render($account, (string) $store->getTranslation('name', $locale), $branches, $password, $locale);
    }

    /** "{store slug}-{4 digits}", free of look-alikes with other stores' accounts. */
    public function generateUsername(Store $store): string
    {
        $base = Str::limit(trim(preg_replace('/[^a-z0-9]+/', '-', Str::lower(Str::ascii((string) ($store->slug ?: $store->getTranslation('name', 'en'))))), '-'), 24, '');
        $base = mb_strlen($base) >= 2 ? rtrim($base, '-') : 'store-'.$store->id;
        for ($i = 0; $i < 50; $i++) {
            $username = $base.'-'.random_int(1000, 9999);
            if (! StoreAccount::query()->withTrashed()->where('username', $username)->exists()) {
                return $username;
            }
        }

        return $base.'-'.Str::lower(Str::random(10));
    }

    /** 14 characters (about 80 bits) from a cryptographically secure source, with every character class. */
    public static function temporaryPassword(int $length = 14): string
    {
        $chars = array_map(fn (string $set) => $set[random_int(0, strlen($set) - 1)], self::PASSWORD_SETS);
        $all = implode('', self::PASSWORD_SETS);
        while (count($chars) < $length) {
            $chars[] = $all[random_int(0, strlen($all) - 1)];
        }
        // Fisher–Yates with random_int (shuffle() is not cryptographically secure).
        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }

        return implode('', $chars);
    }
}
