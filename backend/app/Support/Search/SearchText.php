<?php

namespace App\Support\Search;

/**
 * WAFFRLI (2026-12-31) — one spelling for names and for what customers type.
 *
 * Both sides of a customer search go through normalize(): alef forms become
 * `ا`, `ى` becomes `ي`, diacritics and tatweel are dropped, Arabic and Persian
 * digits become 0-9, letters are lower case and everything that is not a
 * letter or a digit becomes one space.
 *
 * of() joins the languages of a name between bars, e.g. `|الو تشكن|alo chicken|`,
 * so plain LIKE patterns can tell a whole name, its beginning and the
 * beginning of a word apart. A bar never survives normalize().
 */
final class SearchText
{
    /** Letters a longer word may differ in: [from this length => mistakes]. */
    private const MISTAKES = [7 => 2, 4 => 1];

    public static function normalize(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');
        // Diacritics, tatweel and invisible formatting characters leave no gap.
        $text = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}\p{Cf}]/u', '', $text) ?? '';
        $text = strtr($text, [
            'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ى' => 'ي',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ]);

        return trim(preg_replace('/[^\p{L}\p{N}\p{M}]+/u', ' ', mb_strtolower($text)) ?? '');
    }

    /**
     * The stored text of a translated name; null when nothing searchable is left.
     *
     * @param  array<string, mixed>|null  $translations
     */
    public static function of(?array $translations): ?string
    {
        $names = [];
        foreach ($translations ?? [] as $name) {
            if (is_string($name) && ($clean = self::normalize($name)) !== '') {
                $names[$clean] = true;
            }
        }

        return $names === [] ? null : '|'.implode('|', array_map('strval', array_keys($names))).'|';
    }

    /** @return list<string> the words of a normalized text */
    public static function words(string $normalized): array
    {
        return $normalized === '' ? [] : array_values(array_unique(explode(' ', $normalized)));
    }

    /** How many letters of this typed word may be wrong. */
    public static function allowedMistakes(string $word): int
    {
        $length = mb_strlen($word);
        foreach (self::MISTAKES as $from => $mistakes) {
            if ($length >= $from) {
                return $mistakes;
            }
        }

        return 0;
    }

    /**
     * The fewest wrong letters with which the typed word is a word of the
     * stored text; null when it needs more than allowedMistakes().
     */
    public static function mistakes(string $word, ?string $searchText): ?int
    {
        if ($searchText === null || $searchText === '') {
            return null;
        }
        $allowed = self::allowedMistakes($word);
        $letters = [];
        foreach (mb_str_split($word) as $letter) {
            // One byte for each letter of the typed word, so levenshtein() counts letters, not UTF-8 bytes.
            $letters[$letter] ??= chr(count($letters) + 1);
        }
        $typed = strtr($word, $letters);
        $length = mb_strlen($word);
        $best = null;
        foreach (preg_split('/[| ]+/', $searchText, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $candidate) {
            if (abs(mb_strlen($candidate) - $length) > $allowed) {
                continue;
            }
            $bytes = '';
            foreach (mb_str_split($candidate) as $letter) {
                $bytes .= $letters[$letter] ?? "\xFF";
            }
            $distance = levenshtein($typed, $bytes);
            if ($distance <= $allowed && ($best === null || $distance < $best)) {
                $best = $distance;
            }
        }

        return $best;
    }
}
