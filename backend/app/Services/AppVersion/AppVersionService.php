<?php

namespace App\Services\AppVersion;

use App\Exceptions\BusinessRuleException;
use App\Models\Admin;
use App\Models\AppVersion;
use App\Services\Audit\AdminAudit;
use App\Support\AppVersion\SemanticVersion;

/**
 * WAFFRLI (2026-12-20) — "is this installed app up to date?".
 *
 * - Disabled / unconfigured policy → up_to_date (existing installs keep
 *   working until an admin enables a policy).
 * - Installed below the minimum supported (version, build) → mandatory.
 * - Installed below the latest (version, build) → the policy's update_mode
 *   (optional or mandatory).
 * - Otherwise up_to_date.
 *
 * The check is advisory: no other endpoint (login, OTP, this check) is
 * ever refused because of the installed version; the app shows the
 * update screen.
 */
class AppVersionService
{
    public const UP_TO_DATE = 'up_to_date';

    public const OPTIONAL = 'optional';

    public const MANDATORY = 'mandatory';

    public function policy(string $app, string $platform): ?AppVersion
    {
        return AppVersion::query()->where('app_type', $app)->where('platform', $platform)->first();
    }

    /** @return array<string, mixed> */
    public function check(string $app, string $platform, string $version, ?int $build, ?string $locale = null): array
    {
        $policy = $this->policy($app, $platform);
        $active = $policy !== null && $policy->is_enabled && SemanticVersion::isValid($policy->latest_version);

        $status = self::UP_TO_DATE;
        if ($active) {
            if ($policy->min_supported_version !== null && SemanticVersion::isBelow($version, $build, $policy->min_supported_version, $policy->min_supported_build)) {
                $status = self::MANDATORY;
            } elseif (SemanticVersion::isBelow($version, $build, (string) $policy->latest_version, $policy->latest_build)) {
                $status = $policy->update_mode === AppVersion::MODE_MANDATORY ? self::MANDATORY : self::OPTIONAL;
            }
        }

        return [
            'status' => $status,
            'update_available' => $status !== self::UP_TO_DATE,
            'mandatory' => $status === self::MANDATORY,
            'app_type' => $app,
            'platform' => $platform,
            'installed_version' => $version,
            'installed_build' => $build,
            'latest_version' => $active ? $policy->latest_version : null,
            'latest_build' => $active ? $policy->latest_build : null,
            'min_supported_version' => $active ? $policy->min_supported_version : null,
            'min_supported_build' => $active ? $policy->min_supported_build : null,
            'download_url' => $active ? $policy->store_url : null,
            'message' => $active && $status !== self::UP_TO_DATE ? $this->message($policy, $locale ?? app()->getLocale(), $status) : null,
        ];
    }

    protected function message(AppVersion $policy, string $locale, string $status): string
    {
        $messages = is_array($policy->message) ? $policy->message : [];
        foreach (array_unique([$locale, 'ar', 'en']) as $candidate) {
            if (filled($messages[$candidate] ?? null)) {
                return (string) $messages[$candidate];
            }
        }

        return __('messages.app_version.'.$status, [], $locale);
    }

    /** Admin edit with validation and audit. */
    public function update(AppVersion $policy, array $data, ?Admin $admin): AppVersion
    {
        foreach (['latest_version', 'min_supported_version'] as $field) {
            if (filled($data[$field] ?? null) && ! SemanticVersion::isValid((string) $data[$field])) {
                throw new BusinessRuleException(__('admin.app_versions.invalid_version'), 422);
            }
        }
        if (($data['is_enabled'] ?? false) && ! SemanticVersion::isValid($data['latest_version'] ?? null)) {
            throw new BusinessRuleException(__('admin.app_versions.latest_required'), 422);
        }
        if (filled($data['min_supported_version'] ?? null) && filled($data['latest_version'] ?? null)
            && SemanticVersion::isBelow((string) $data['latest_version'], $data['latest_build'] ?? null, (string) $data['min_supported_version'], $data['min_supported_build'] ?? null)) {
            throw new BusinessRuleException(__('admin.app_versions.min_above_latest'), 422);
        }
        if (filled($data['store_url'] ?? null) && ! preg_match('#^https://#i', (string) $data['store_url'])) {
            throw new BusinessRuleException(__('admin.app_versions.invalid_url'), 422);
        }
        $data['update_mode'] = in_array($data['update_mode'] ?? null, [AppVersion::MODE_OPTIONAL, AppVersion::MODE_MANDATORY], true) ? $data['update_mode'] : AppVersion::MODE_OPTIONAL;
        $message = [];
        foreach (['ar', 'en'] as $l) {
            $text = trim((string) ($data['message'][$l] ?? ''));
            $message[$l] = $text === '' ? null : mb_substr($text, 0, 500);
        }
        $data['message'] = array_filter($message) === [] ? null : $message;
        foreach (['latest_version', 'min_supported_version', 'store_url'] as $field) {
            $data[$field] = filled($data[$field] ?? null) ? trim((string) $data[$field]) : null;
        }
        foreach (['latest_build', 'min_supported_build'] as $field) {
            $data[$field] = filled($data[$field] ?? null) ? (int) $data[$field] : null;
        }

        $policy->fill(collect($data)->only($policy->getFillable())->all() + ['updated_by_admin_id' => $admin?->id])->save();
        AdminAudit::log('settings.app_version_updated', $policy, [
            'app_type' => $policy->app_type, 'platform' => $policy->platform, 'enabled' => $policy->is_enabled,
            'latest' => $policy->latest_version, 'min' => $policy->min_supported_version, 'mode' => $policy->update_mode,
        ], $admin);

        return $policy;
    }
}
