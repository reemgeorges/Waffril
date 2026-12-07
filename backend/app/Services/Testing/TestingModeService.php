<?php

namespace App\Services\Testing;

use App\Exceptions\BusinessRuleException;
use App\Models\Admin;
use App\Models\Setting;
use App\Models\User;
use App\Services\Audit\AdminAudit;
use App\Support\Auth\AdminPermissions;
use App\Support\Settings\PlatformSettings;
use App\Support\Testing\TestingMode;

/**
 * WAFFRLI (2026-12-07) — switches testing mode and authorises EXISTING
 * customers as test accounts. Every change needs `testing.manage`, is
 * audited, and never creates a customer.
 */
class TestingModeService
{
    public function setMode(Admin $admin, bool $enabled): void
    {
        $this->setSetting($admin, TestingMode::MODE_KEY, $enabled, 'testing.mode_changed');
    }

    public function setBranchBypass(Admin $admin, bool $enabled): void
    {
        $this->setSetting($admin, TestingMode::BYPASS_KEY, $enabled, 'testing.bypass_changed');
    }

    public function authorizeCustomer(Admin $admin, User $user, bool $authorized): User
    {
        $this->authorize($admin);
        if ($authorized && ($user->trashed() || ! $user->is_active || $user->isSuspended())) {
            throw new BusinessRuleException(__('messages.testing.account_not_eligible'), 422);
        }
        if ((bool) $user->is_test_account === $authorized) {
            return $user;
        }
        // Revocation only clears the live flag: who authorised and when is kept, so the
        // account's test orders, PLUS memberships and wallet rows stay isolated from reports.
        $user->forceFill($authorized ? [
            'is_test_account' => true,
            'test_authorized_by_admin_id' => $admin->getKey(),
            'test_authorized_at' => now(),
        ] : ['is_test_account' => false])->save();
        AdminAudit::log($authorized ? 'testing.account_authorized' : 'testing.account_revoked', $user, ['customer_id' => $user->id], $admin);

        return $user;
    }

    protected function setSetting(Admin $admin, string $key, bool $value, string $action): void
    {
        $this->authorize($admin);
        $setting = Setting::query()->firstOrNew(['key' => $key]);
        if ($setting->exists && (bool) $setting->value === $value) {
            return;
        }
        $setting->fill(['value' => $value, 'is_monetary' => false, 'updated_by_admin_id' => $admin->id])->save();
        PlatformSettings::forgetMemo();
        AdminAudit::log($action, null, ['key' => $key, 'enabled' => $value], $admin);
    }

    protected function authorize(Admin $admin): void
    {
        if (! AdminPermissions::allows($admin, 'testing.manage')) {
            throw new BusinessRuleException(__('admin.errors.forbidden'), 403);
        }
    }
}
