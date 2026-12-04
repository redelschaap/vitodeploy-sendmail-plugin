<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support;

/**
 * DMARC record helpers (RFC 7489).
 */
final class Dmarc
{
    public static function recordName(string $domain): string
    {
        return '_dmarc.'.$domain;
    }

    /**
     * @param  array<int, string>  $txtRecords
     * @return array<int, string>
     */
    public static function records(array $txtRecords): array
    {
        return array_values(array_filter(
            $txtRecords,
            fn (string $txt) => preg_match('/^\s*v\s*=\s*DMARC1\s*(;|$)/i', $txt) === 1
        ));
    }

    public static function proposal(string $domain): string
    {
        return 'v=DMARC1; p=none; rua=mailto:dmarc-reports@'.$domain;
    }

    /**
     * Syntax problems in a DMARC record; an empty array means the record is valid.
     *
     * @return array<int, string>
     */
    public static function validate(string $record): array
    {
        $errors = [];

        $first = trim(explode(';', $record, 2)[0]);
        if (preg_match('/^v\s*=\s*DMARC1$/', $first) !== 1) {
            $errors[] = 'The record must start with "v=DMARC1" (case-sensitive).';
        }

        $tags = Txt::tags($record);

        if (! array_key_exists('p', $tags)) {
            $errors[] = 'The required "p" tag (policy) is missing.';
        }

        foreach (['p', 'sp'] as $tag) {
            if (array_key_exists($tag, $tags) && ! in_array(strtolower($tags[$tag]), ['none', 'quarantine', 'reject'], true)) {
                $errors[] = "\"$tag={$tags[$tag]}\" is invalid; use none, quarantine or reject.";
            }
        }

        foreach (['adkim', 'aspf'] as $tag) {
            if (array_key_exists($tag, $tags) && ! in_array(strtolower($tags[$tag]), ['r', 's'], true)) {
                $errors[] = "\"$tag={$tags[$tag]}\" is invalid; use r (relaxed) or s (strict).";
            }
        }

        if (array_key_exists('pct', $tags) && (preg_match('/^\d{1,3}$/', $tags['pct']) !== 1 || (int) $tags['pct'] > 100)) {
            $errors[] = "\"pct={$tags['pct']}\" must be a number from 0 to 100.";
        }

        if (array_key_exists('ri', $tags) && preg_match('/^\d+$/', $tags['ri']) !== 1) {
            $errors[] = "\"ri={$tags['ri']}\" must be a number of seconds.";
        }

        if (array_key_exists('fo', $tags) && preg_match('/^[01ds](\s*:\s*[01ds])*$/i', $tags['fo']) !== 1) {
            $errors[] = "\"fo={$tags['fo']}\" is invalid; use 0, 1, d and/or s separated by colons.";
        }

        foreach (['rua', 'ruf'] as $tag) {
            if (! array_key_exists($tag, $tags)) {
                continue;
            }
            foreach (explode(',', $tags[$tag]) as $uri) {
                $uri = trim($uri);
                // An optional size limit like "!10m" may follow the URI.
                $address = preg_replace('/!\d+[kmgt]?$/i', '', $uri) ?? $uri;
                if (! str_starts_with(strtolower($address), 'mailto:') || ! Rules::isEmail(substr($address, 7))) {
                    $errors[] = "\"$tag\" contains an invalid address \"$uri\"; use mailto:address@example.com.";
                }
            }
        }

        return $errors;
    }

    public static function policy(string $record): ?string
    {
        $tags = Txt::tags($record);

        return isset($tags['p']) ? strtolower($tags['p']) : null;
    }
}
