<?php

namespace App\Support\AppVersion;

/**
 * WAFFRLI (2026-12-20) — numeric version comparison for mobile apps.
 * "1.10.0" > "1.9.9" (never a string comparison). Accepts 1 to 4 numeric
 * parts with an optional leading "v", pre-release ("-beta.1") and build
 * metadata ("+45") suffixes, which are ignored for ordering; missing parts
 * count as 0 ("2" == "2.0.0"). The build number is compared only when the
 * versions are equal.
 */
final class SemanticVersion
{
    /** @return list<int>|null */
    public static function parse(?string $version): ?array
    {
        if ($version === null) {
            return null;
        }
        $core = preg_replace('/[-+].*$/', '', ltrim(trim($version), 'vV'));
        if (! preg_match('/^\d{1,6}(\.\d{1,6}){0,3}$/', (string) $core)) {
            return null;
        }
        $parts = array_map('intval', explode('.', (string) $core));

        return array_pad($parts, 4, 0);
    }

    public static function isValid(?string $version): bool
    {
        return self::parse($version) !== null;
    }

    /** -1, 0 or 1; invalid versions sort lowest. */
    public static function compare(?string $a, ?string $b): int
    {
        $x = self::parse($a);
        $y = self::parse($b);
        if ($x === null || $y === null) {
            return ($x === null ? 0 : 1) <=> ($y === null ? 0 : 1);
        }

        return $x <=> $y;
    }

    /**
     * Is the installed (version, build) strictly below the target (version, build)?
     * A null target build ignores builds; a null installed build counts as 0.
     */
    public static function isBelow(string $installed, ?int $installedBuild, string $target, ?int $targetBuild): bool
    {
        $cmp = self::compare($installed, $target);
        if ($cmp !== 0) {
            return $cmp < 0;
        }

        return $targetBuild !== null && (int) ($installedBuild ?? 0) < $targetBuild;
    }
}
