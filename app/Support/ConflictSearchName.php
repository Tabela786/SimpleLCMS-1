<?php

namespace App\Support;

/**
 * Turns a name into a comparable key so "Acme Ltd" and "acme limited"
 * and "J. Smith" can be lined up. The search and the "does this check
 * cover these people?" rule both use this key.
 */
class ConflictSearchName
{
    public static function key(string $name): string
    {
        $name = self::basic($name);
        $name = preg_replace('/\b(limited|ltd)\b/u', 'ltd', $name) ?? $name;
        $name = preg_replace('/\b(incorporated|inc)\b/u', 'inc', $name) ?? $name;
        $name = preg_replace('/\b(company|co)\b/u', 'co', $name) ?? $name;
        $name = preg_replace('/\s+/u', ' ', trim($name)) ?? '';

        return trim($name);
    }

    public static function basic(string $name): string
    {
        $name = trim($name);
        if (class_exists(\Transliterator::class)) {
            $converted = \Transliterator::create('NFD; [:Nonspacing Mark:] Remove; NFC')?->transliterate($name);
            if (is_string($converted) && $converted !== '') {
                $name = $converted;
            }
        }

        $name = mb_strtolower($name);
        $name = str_replace('&', ' and ', $name);
        $name = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $name) ?? $name;
        $name = preg_replace('/\s+/u', ' ', trim($name)) ?? '';

        $titles = ['mr', 'mrs', 'ms', 'miss', 'mx', 'dr', 'prof', 'sir', 'dame', 'lord', 'lady', 'rev'];
        $tokens = array_values(array_filter(explode(' ', $name), fn ($token) => $token !== '' && ! in_array($token, $titles, true)));

        return implode(' ', $tokens);
    }
}
