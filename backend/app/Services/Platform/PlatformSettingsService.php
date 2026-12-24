<?php

namespace App\Services\Platform;

use App\Exceptions\BusinessRuleException;
use App\Models\Admin;
use App\Models\Category;
use App\Models\Setting;
use App\Models\StoreCategory;
use App\Services\Audit\AdminAudit;
use App\Support\Auth\AdminPermissions;
use App\Support\Phone\PhoneNumber;
use App\Support\Settings\PlatformSettings;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/**
 * WAFFRLI (2026-10-31) — saves the typed platform settings
 * (PlatformSettings::definitions()) with validation and an audit entry.
 */
class PlatformSettingsService
{
    /** @param array<string, mixed> $values keyed by setting key */
    public function save(array $values, Admin $admin): void
    {
        if (! AdminPermissions::allows($admin, 'settings.manage')) {
            throw new BusinessRuleException(__('admin.errors.forbidden'), 403);
        }

        $definitions = PlatformSettings::definitions();
        $changed = [];
        $this->validateFulfilment($values);

        DB::transaction(function () use ($values, $definitions, $admin, &$changed) {
            foreach ($values as $key => $value) {
                if (! isset($definitions[$key])) {
                    continue;
                }

                $value = $this->normalize($key, $definitions[$key]['type'], $value);
                $setting = Setting::query()->firstOrNew(['key' => $key]);
                if ($setting->exists && $setting->value === $value) {
                    continue;
                }

                if ($value === null) {
                    if ($setting->exists) {
                        $setting->delete();
                        $changed[] = $key;
                    }

                    continue;
                }

                $setting->fill([
                    'value' => $value,
                    'is_monetary' => (bool) ($definitions[$key]['monetary'] ?? false),
                    'updated_by_admin_id' => $admin->id,
                ])->save();
                $changed[] = $key;
            }
        });

        if ($changed !== []) {
            AdminAudit::log('settings.updated', null, ['keys' => $changed], $admin);
        }
    }

    /**
     * 2026-12-26 (phase 6) — the preparation settings depend on each other: the
     * reminder comes before the deadline, and minimum ≤ default ≤ maximum.
     * Checked against the values being saved merged over the stored ones.
     * Orders already in progress keep the deadlines they were given.
     *
     * @param  array<string, mixed>  $values
     */
    protected function validateFulfilment(array $values): void
    {
        if (array_filter(array_keys($values), fn ($key) => str_starts_with((string) $key, 'fulfilment.')) === []) {
            return;
        }
        $of = function (string $key) use ($values): int {
            $key = 'fulfilment.'.$key;
            $value = $values[$key] ?? null;

            return $value === null || $value === '' ? (int) (array_key_exists($key, $values) ? PlatformSettings::definitions()[$key]['default'] : PlatformSettings::get($key)) : (int) $value;
        };
        if ($of('confirmation_reminder_minutes') >= $of('confirmation_deadline_minutes')) {
            throw new BusinessRuleException(__('fulfilment.errors.settings_reminder_before_deadline'), 422, errorCode: 'invalid_setting');
        }
        if ($of('min_preparation_minutes') > $of('default_preparation_minutes') || $of('default_preparation_minutes') > $of('max_preparation_minutes')) {
            throw new BusinessRuleException(__('fulfilment.errors.settings_preparation_range'), 422, errorCode: 'invalid_setting');
        }
    }

    protected function normalize(string $key, string $type, mixed $value): mixed
    {
        if ($value === '' || $value === null) {
            return null;
        }
        if ($type === 'translated') {
            $value = collect(PlatformSettings::translations(is_array($value) ? $value : (string) $value))
                ->map(fn ($text) => $text === null ? null : (mb_substr(trim((string) $text), 0, 500) ?: null));

            return $value->filter()->isEmpty() ? null : $value->all();
        }

        $definition = PlatformSettings::definitions()[$key] ?? [];
        if ($type === 'phone_list') {
            return $this->phoneList($key, $value, (int) ($definition['max_items'] ?? 20));
        }

        return match ($type) {
            'int' => $this->int($key, $value, (int) ($definition['min'] ?? 0), (int) ($definition['max'] ?? 100000)),
            'select' => in_array((string) $value, $definition['options'] ?? [], true) ? (string) $value : $this->invalid($key),
            'bool' => (bool) $value,
            'phone' => preg_match('/^\+[1-9]\d{6,14}$/', (string) $value) ? (string) $value : $this->invalid($key),
            'email' => filter_var(trim((string) $value), FILTER_VALIDATE_EMAIL) && mb_strlen(trim((string) $value)) <= 254 ? mb_strtolower(trim((string) $value)) : $this->invalid($key),
            'text' => mb_substr(trim((string) $value), 0, 2000) ?: null,
            'timezone' => in_array($value, timezone_identifiers_list(), true) ? $value : $this->invalid($key),
            'latitude' => is_numeric($value) && abs((float) $value) <= 90 ? round((float) $value, 7) : $this->invalid($key),
            'longitude' => is_numeric($value) && abs((float) $value) <= 180 ? round((float) $value, 7) : $this->invalid($key),
            // Stored units of the driver pay currency, as an exact decimal string.
            'money' => is_numeric($value) && (float) $value >= 0 && (float) $value <= 1000000000 && preg_match('/^\d+(\.\d{1,4})?$/', (string) $value)
                ? (string) BigDecimal::of((string) $value)->stripTrailingZeros() : $this->invalid($key),
            'store_category' => StoreCategory::query()->whereKey($value)->exists() ? (int) $value : $this->invalid($key),
            'product_category' => Category::query()->whereKey($value)->exists() ? (int) $value : $this->invalid($key),
            default => mb_substr(trim((string) $value), 0, 500) ?: null,
        };
    }

    /**
     * 2026-12-20 — support numbers: each phone normalized to E.164 ("09…" and
     * "011…" become "+963…"), labels trimmed per language, duplicates and
     * empty rows refused. The list order is the display order. Empty → null.
     */
    protected function phoneList(string $key, mixed $value, int $max): ?array
    {
        if (! is_array($value)) {
            $this->invalid($key);
        }
        $rows = [];
        $seen = [];
        foreach (array_values($value) as $entry) {
            if (! is_array($entry)) {
                $this->invalid($key);
            }
            $raw = trim((string) ($entry['phone'] ?? ''));
            if ($raw === '') {
                continue;
            }
            $phone = PhoneNumber::contact($raw);
            if ($phone === null || isset($seen[$phone])) {
                $this->invalid($key);
            }
            $seen[$phone] = true;
            $labels = is_array($entry['label'] ?? null) ? $entry['label'] : [];
            $label = collect(['ar', 'en'])->mapWithKeys(fn ($l) => [$l => mb_substr(trim((string) ($labels[$l] ?? '')), 0, 60) ?: null]);
            $rows[] = [
                'phone' => $phone,
                'label' => $label->filter()->isEmpty() ? null : $label->all(),
                'whatsapp' => (bool) ($entry['whatsapp'] ?? false),
                'active' => (bool) ($entry['active'] ?? true),
            ];
        }
        if (count($rows) > $max) {
            $this->invalid($key);
        }

        return $rows === [] ? null : $rows;
    }

    protected function int(string $key, mixed $value, int $min = 0, int $max = 100000): int
    {
        if (! is_numeric($value) || (int) $value < $min || (int) $value > $max) {
            $this->invalid($key);
        }

        return (int) $value;
    }

    protected function invalid(string $key): never
    {
        throw new BusinessRuleException(__('admin.errors.invalid_setting', ['key' => $key]));
    }
}
