<?php

namespace App\Support\Phone;

/**
 * WAFFRLI (2026-11-03) — E.164 normalization for customer phones.
 * "+963 912-345-678", "00963912345678" and "0912345678" (with the default
 * country code 963) all become "+963912345678". Returns null when the
 * result is not a plausible E.164 number.
 *
 * 2026-12-05:
 *  - Country rules (config waffrli.customer.phone_rules) validate the
 *    national part: for Syria (963) a mobile is 9 + 8 digits, so
 *    "938764750" -> "+963938764750", while "+963 11 234 5678" (a landline)
 *    or a number with a digit missing is refused.
 *  - A number typed with the country code but without "+" or "00"
 *    ("963938764750") is no longer prefixed twice ("+963963938764750").
 *  - The country can be given per call (the optional `country_code` field
 *    of the customer phone requests); the default stays 963.
 */
final class PhoneNumber
{
    public static function normalize(?string $input, ?string $defaultCountryCode = null): ?string
    {
        if ($input === null) {
            return null;
        }
        $value = preg_replace('/[\s\-().\x{200E}\x{200F}\x{202A}-\x{202E}]/u', '', trim($input));
        $value = strtr((string) $value, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
        if ($value === '' || ! preg_match('/^\+?\d+$/', $value)) {
            return null;
        }

        if (str_starts_with($value, '+')) {
            $e164 = $value;
        } elseif (str_starts_with($value, '00')) {
            $e164 = '+'.substr($value, 2);
        } else {
            $country = self::countryCode($defaultCountryCode);
            if ($country === null) {
                return null;
            }
            $national = ltrim($value, '0');
            $e164 = self::alreadyHasCountryCode($national, $country)
                ? '+'.$national
                : '+'.$country.$national;
        }

        if (! preg_match('/^\+[1-9]\d{6,14}$/', $e164)) {
            return null;
        }

        return self::passesCountryRule($e164) ? $e164 : null;
    }

    /**
     * 2026-12-20 — customer and driver authentication accept Syrian mobile
     * numbers only. "0938764750", "938764750", "+963938764750",
     * "00963938764750" and "963938764750" (spaces, dashes, Arabic-Indic
     * digits allowed) all become "+963938764750". Landlines ("011…"),
     * numbers with a digit missing or extra, and any other country are
     * refused (null) — before any OTP is generated or sent.
     */
    public const SYRIA = '963';

    public const SYRIAN_MOBILE = '/^\+9639\d{8}$/';

    public static function syrianMobile(?string $input): ?string
    {
        if ($input === null) {
            return null;
        }
        $value = preg_replace('/[\s\-().\x{200E}\x{200F}\x{202A}-\x{202E}]/u', '', trim($input));
        $value = strtr((string) $value, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
        if (! preg_match('/^\+?\d+$/', (string) $value)) {
            return null;
        }
        $digits = ltrim((string) $value, '+');
        if (str_starts_with((string) $value, '+')) {
            $national = str_starts_with($digits, self::SYRIA) ? substr($digits, 3) : null;
        } elseif (str_starts_with($digits, '00')) {
            $national = str_starts_with(substr($digits, 2), self::SYRIA) ? substr($digits, 5) : null;
        } elseif (strlen($digits) === 12 && str_starts_with($digits, self::SYRIA.'9')) {
            $national = substr($digits, 3);
        } else {
            $national = str_starts_with($digits, '0') ? substr($digits, 1) : $digits;
        }
        if ($national === null || ! preg_match('/^9\d{8}$/', $national)) {
            return null;
        }

        return '+'.self::SYRIA.$national;
    }

    /**
     * 2026-12-20 — a contact number (support lines may be landlines): E.164
     * from "+…", "00…", a Syrian national "0…" (→ +963…) or "963…", without
     * the mobile-only country rule. Null when not plausible E.164.
     */
    public static function contact(?string $input): ?string
    {
        if ($input === null) {
            return null;
        }
        $value = preg_replace('/[\s\-().\x{200E}\x{200F}\x{202A}-\x{202E}]/u', '', trim($input));
        $value = strtr((string) $value, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
        if (! preg_match('/^\+?\d+$/', (string) $value)) {
            return null;
        }
        $e164 = match (true) {
            str_starts_with($value, '+') => $value,
            str_starts_with($value, '00') => '+'.substr($value, 2),
            str_starts_with($value, '0') => '+'.self::SYRIA.substr($value, 1),
            default => '+'.$value,
        };

        return preg_match('/^\+[1-9]\d{6,14}$/', $e164) ? $e164 : null;
    }

    public static function isSyrianMobile(?string $e164): bool
    {
        return $e164 !== null && preg_match(self::SYRIAN_MOBILE, $e164) === 1;
    }

    /** "963", "+963" or "00963" -> "963"; null when it is not a country calling code. */
    public static function countryCode(?string $value): ?string
    {
        $raw = $value ?? (string) config('waffrli.customer.default_country_code', '963');
        $code = preg_replace('/^(\+|00)/', '', trim($raw));

        return preg_match('/^[1-9]\d{0,2}$/', (string) $code) ? $code : null;
    }

    /** "963938764750" typed without "+": the national rule matches what follows 963, not the whole. */
    private static function alreadyHasCountryCode(string $digits, string $country): bool
    {
        $rule = self::rules()[$country] ?? null;
        if ($rule === null || ! str_starts_with($digits, $country)) {
            return false;
        }

        return preg_match($rule, substr($digits, strlen($country))) === 1 && preg_match($rule, $digits) !== 1;
    }

    private static function passesCountryRule(string $e164): bool
    {
        $digits = substr($e164, 1);
        $codes = array_keys(self::rules());
        usort($codes, fn ($a, $b) => strlen((string) $b) <=> strlen((string) $a));
        foreach ($codes as $code) {
            $code = (string) $code;
            if (str_starts_with($digits, $code)) {
                return preg_match(self::rules()[$code], substr($digits, strlen($code))) === 1;
            }
        }

        return true;
    }

    /** @return array<string, string> country calling code => regex for the national number */
    private static function rules(): array
    {
        $rules = config('waffrli.customer.phone_rules', []);

        return is_array($rules) ? array_map('strval', $rules) : [];
    }
}
