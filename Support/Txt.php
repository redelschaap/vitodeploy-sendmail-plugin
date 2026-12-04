<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support;

/**
 * Helpers for TXT record values.
 */
final class Txt
{
    /**
     * Join the character-strings of one TXT record as printed by `dig +short`
     * (`"part one" "part two"`) into a single value.
     */
    public static function joinQuoted(string $line): string
    {
        $line = trim($line);

        if (! str_contains($line, '"')) {
            return $line;
        }

        preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"/', $line, $matches);

        $value = implode('', $matches[1]);

        // Unescape \" and \\ ; decimal escapes (\059) are rare in SPF/DKIM/DMARC but handle them anyway.
        $value = preg_replace_callback('/\\\\(\d{3})/', fn (array $m) => chr((int) $m[1]), $value) ?? $value;

        return stripslashes($value);
    }

    /**
     * Split a TXT value into character-strings of at most $max bytes.
     *
     * @return array<int, string>
     */
    public static function split(string $value, int $max = 255): array
    {
        if ($value === '') {
            return [''];
        }

        return str_split($value, $max);
    }

    /**
     * Value in zone file notation: each character-string quoted, separated by a space.
     */
    public static function quoted(string $value, int $max = 255): string
    {
        return implode(' ', array_map(
            fn (string $part) => '"'.addcslashes($part, '"\\').'"',
            self::split($value, $max)
        ));
    }

    /**
     * Parse `tag=value; tag=value` style records (DKIM, DMARC).
     *
     * @return array<string, string> lowercase tag => trimmed value (first occurrence wins)
     */
    public static function tags(string $value): array
    {
        $tags = [];

        foreach (explode(';', $value) as $part) {
            $part = trim($part);
            if ($part === '' || ! str_contains($part, '=')) {
                continue;
            }

            [$tag, $tagValue] = array_map('trim', explode('=', $part, 2));
            $tag = strtolower($tag);

            if (! array_key_exists($tag, $tags)) {
                $tags[$tag] = $tagValue;
            }
        }

        return $tags;
    }
}
