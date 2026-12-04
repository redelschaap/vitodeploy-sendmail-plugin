<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support;

use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Dns\DnsResults;

/**
 * A pragmatic SPF evaluator for "is this server allowed to send for this domain?".
 *
 * It follows RFC 7208 evaluation order for ip4, ip6, a, mx, include, redirect
 * and all. include/redirect are followed one level deep; anything deeper, ptr,
 * exists and macros make the outcome "unknown" instead of guessing.
 */
final class Spf
{
    public const PASS = 'pass';

    public const FAIL = 'fail';

    public const SOFTFAIL = 'softfail';

    public const NEUTRAL = 'neutral';

    /** No mechanism matched (treated as neutral by receivers). */
    public const NO_MATCH = 'no-match';

    public const UNKNOWN = 'unknown';

    /** Answers are missing: fetch DnsResults::missing() and evaluate again. */
    public const PENDING = 'pending';

    private const LOOKUP_MECHANISMS = ['include', 'a', 'mx', 'ptr', 'exists'];

    /**
     * SPF records among the TXT records of a name.
     *
     * @param  array<int, string>  $txtRecords
     * @return array<int, string>
     */
    public static function records(array $txtRecords): array
    {
        return array_values(array_filter(
            $txtRecords,
            fn (string $txt) => preg_match('/^v=spf1(\s|$)/i', trim($txt)) === 1
        ));
    }

    /**
     * @return array<int, array{qualifier: string, name: string, value: ?string, raw: string, modifier: bool}>
     */
    public static function terms(string $record): array
    {
        $terms = [];
        $parts = preg_split('/\s+/', trim($record)) ?: [];
        array_shift($parts); // v=spf1

        foreach ($parts as $raw) {
            if ($raw === '') {
                continue;
            }

            // Modifiers: name=value (redirect=, exp=, unknown ones).
            if (preg_match('/^([a-z][a-z0-9_.-]*)=(.*)$/i', $raw, $m) === 1) {
                $terms[] = ['qualifier' => '', 'name' => strtolower($m[1]), 'value' => $m[2], 'raw' => $raw, 'modifier' => true];

                continue;
            }

            $qualifier = '+';
            if (in_array($raw[0], ['+', '-', '~', '?'], true)) {
                $qualifier = $raw[0];
                $raw = substr($raw, 1);
            }

            $name = strtolower((string) preg_replace('/[:\/].*$/', '', $raw));
            $value = null;
            if (preg_match('/^[a-z0-9]+[:](.*)$/i', $raw, $m) === 1) {
                $value = $m[1];
            } elseif (preg_match('/^[a-z0-9]+(\/.*)$/i', $raw, $m) === 1) {
                $value = $m[1]; // a/24, mx//64
            }

            $terms[] = ['qualifier' => $qualifier, 'name' => $name, 'value' => $value, 'raw' => ($qualifier === '+' ? '' : $qualifier).$raw, 'modifier' => false];
        }

        return $terms;
    }

    /**
     * Number of DNS-querying terms at the top level of a record.
     */
    public static function lookupCount(string $record): int
    {
        $count = 0;
        foreach (self::terms($record) as $term) {
            if (($term['modifier'] && $term['name'] === 'redirect') || (! $term['modifier'] && in_array($term['name'], self::LOOKUP_MECHANISMS, true))) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Evaluate whether $ip is allowed by the SPF record of $domain.
     *
     * @return array{result: string, via: ?string, notes: array<int, string>}
     */
    public static function evaluate(string $record, string $ip, string $domain, DnsResults $dns, int $depth = 0): array
    {
        $notes = [];
        // Terms we cannot evaluate could match before the next one does. An
        // unknown "+" term can only turn the outcome into a pass, others could
        // turn it into anything.
        $uncertainPass = false;
        $uncertainOther = false;
        $pending = false;
        $redirect = null;

        foreach (self::terms($record) as $term) {
            if ($term['modifier']) {
                if ($term['name'] === 'redirect') {
                    $redirect = $term['value'];
                }

                continue;
            }

            $outcome = self::matchTerm($term, $ip, $domain, $dns, $depth, $notes);

            if ($outcome === self::PENDING) {
                $pending = true;

                continue;
            }

            if ($outcome === self::UNKNOWN) {
                if ($term['qualifier'] === '+') {
                    $uncertainPass = true;
                } else {
                    $uncertainOther = true;
                }

                continue;
            }

            if ($outcome === true) {
                $result = self::qualifierResult($term['qualifier']);

                if ($pending) {
                    return ['result' => self::PENDING, 'via' => null, 'notes' => $notes];
                }

                if ($uncertainOther || ($uncertainPass && $result !== self::PASS)) {
                    $notes[] = "The record contains terms before `{$term['raw']}` that could not be evaluated.";

                    return ['result' => self::UNKNOWN, 'via' => $term['raw'], 'notes' => $notes];
                }

                return ['result' => $result, 'via' => $term['raw'], 'notes' => $notes];
            }
        }

        if ($pending) {
            return ['result' => self::PENDING, 'via' => null, 'notes' => $notes];
        }

        // A redirect only applies when no mechanism matched (an "all" always matches).
        if ($redirect !== null) {
            if ($depth >= 1) {
                $notes[] = "Nested redirect to `$redirect` is not followed.";

                return ['result' => self::UNKNOWN, 'via' => null, 'notes' => $notes];
            }

            $sub = self::subRecord($redirect, $dns, $notes);
            if ($sub === self::PENDING || $sub === self::UNKNOWN) {
                return ['result' => $sub, 'via' => null, 'notes' => $notes];
            }

            $evaluation = self::evaluate($sub, $ip, strtolower($redirect), $dns, $depth + 1);
            $evaluation['notes'] = array_merge($notes, $evaluation['notes']);
            if ($evaluation['via'] !== null) {
                $evaluation['via'] = "redirect=$redirect ({$evaluation['via']})";
            }

            return $evaluation;
        }

        if ($uncertainPass || $uncertainOther) {
            return ['result' => self::UNKNOWN, 'via' => null, 'notes' => $notes];
        }

        return ['result' => self::NO_MATCH, 'via' => null, 'notes' => $notes];
    }

    /**
     * Add the given mechanisms (e.g. ["ip4:192.0.2.1"]) to a record, before the
     * `all` mechanism or redirect modifier. Existing mechanisms are kept as-is.
     *
     * @param  array<int, string>  $mechanisms
     */
    public static function withMechanisms(string $record, array $mechanisms): string
    {
        $parts = preg_split('/\s+/', trim($record)) ?: [];
        $existing = array_map('strtolower', $parts);
        $mechanisms = array_values(array_filter($mechanisms, fn (string $m) => ! in_array(strtolower($m), $existing, true)));

        if ($mechanisms === []) {
            return implode(' ', $parts);
        }

        $insertAt = count($parts);
        foreach ($parts as $i => $part) {
            if ($i > 0 && preg_match('/^([+\-~?]?all|redirect=.*)$/i', $part) === 1) {
                $insertAt = $i;
                break;
            }
        }

        array_splice($parts, $insertAt, 0, $mechanisms);

        return implode(' ', $parts);
    }

    /**
     * @param  array<int, string>  $mechanisms
     */
    public static function newRecord(array $mechanisms): string
    {
        return trim('v=spf1 '.implode(' ', $mechanisms).' ~all');
    }

    public static function ipMechanism(string $ip): string
    {
        return (str_contains($ip, ':') ? 'ip6:' : 'ip4:').$ip;
    }

    /**
     * @param  array{qualifier: string, name: string, value: ?string, raw: string, modifier: bool}  $term
     * @param  array<int, string>  $notes
     */
    private static function matchTerm(array $term, string $ip, string $domain, DnsResults $dns, int $depth, array &$notes): bool|string
    {
        $isV6 = str_contains($ip, ':');
        $value = $term['value'];

        if ($value !== null && str_contains($value, '%')) {
            $notes[] = "`{$term['raw']}` uses SPF macros, which are not evaluated.";

            return self::UNKNOWN;
        }

        switch ($term['name']) {
            case 'all':
                return true;

            case 'ip4':
            case 'ip6':
                if ($value === null || ($term['name'] === 'ip6') !== $isV6) {
                    return false;
                }

                return self::cidrMatch($ip, $value);

            case 'a':
            case 'mx':
                [$target, $cidr4, $cidr6] = self::parseDomainSpec($value, $domain);
                $cidr = $isV6 ? $cidr6 : $cidr4;
                $addressType = $isV6 ? 'AAAA' : 'A';

                $hosts = [$target];
                if ($term['name'] === 'mx') {
                    $mx = $dns->get('MX', $target);
                    if ($mx === null) {
                        return self::PENDING;
                    }
                    if ($mx->failed) {
                        $notes[] = "MX lookup for `$target` failed: {$mx->error}";

                        return self::UNKNOWN;
                    }
                    $hosts = array_values(array_filter($mx->records, fn (string $h) => $h !== ''));
                    if (count($hosts) > 10) {
                        $notes[] = "`$target` has more than 10 MX hosts.";

                        return self::UNKNOWN;
                    }
                }

                $pending = false;
                foreach ($hosts as $host) {
                    $answer = $dns->get($addressType, $host);
                    if ($answer === null) {
                        $pending = true;

                        continue;
                    }
                    if ($answer->failed) {
                        $notes[] = "$addressType lookup for `$host` failed: {$answer->error}";

                        return self::UNKNOWN;
                    }
                    foreach ($answer->records as $address) {
                        if (self::cidrMatch($ip, $address.'/'.$cidr)) {
                            return true;
                        }
                    }
                }

                return $pending ? self::PENDING : false;

            case 'include':
                if ($value === null || $value === '') {
                    return false;
                }
                if ($depth >= 1) {
                    $notes[] = "Nested `include:$value` is not followed (only one level is checked).";

                    return self::UNKNOWN;
                }

                $sub = self::subRecord($value, $dns, $notes);
                if ($sub === self::PENDING || $sub === self::UNKNOWN) {
                    return $sub;
                }

                $evaluation = self::evaluate($sub, $ip, strtolower($value), $dns, $depth + 1);
                array_push($notes, ...$evaluation['notes']);

                return match ($evaluation['result']) {
                    self::PASS => true,
                    self::PENDING => self::PENDING,
                    self::UNKNOWN => self::UNKNOWN,
                    default => false,
                };

            case 'ptr':
            case 'exists':
                $notes[] = "`{$term['raw']}` is not evaluated.";

                return self::UNKNOWN;

            default:
                $notes[] = "Unknown mechanism `{$term['raw']}`.";

                return self::UNKNOWN;
        }
    }

    /**
     * @param  array<int, string>  $notes
     */
    private static function subRecord(string $name, DnsResults $dns, array &$notes): string
    {
        $name = strtolower($name);

        if (! DnsResults::isQueryableName($name)) {
            $notes[] = "`$name` is not a domain name that can be checked.";

            return self::UNKNOWN;
        }

        $answer = $dns->get('TXT', $name);
        if ($answer === null) {
            return self::PENDING;
        }
        if ($answer->failed) {
            $notes[] = "TXT lookup for `$name` failed: {$answer->error}";

            return self::UNKNOWN;
        }

        $records = self::records($answer->records);
        if (count($records) !== 1) {
            $notes[] = count($records) === 0
                ? "`$name` has no SPF record (receivers treat this as a permanent error)."
                : "`$name` has multiple SPF records (receivers treat this as a permanent error).";

            return self::UNKNOWN;
        }

        return $records[0];
    }

    /**
     * @return array{0: string, 1: int, 2: int}
     */
    private static function parseDomainSpec(?string $value, string $domain): array
    {
        $target = $domain;
        $cidr4 = 32;
        $cidr6 = 128;
        $value ??= '';

        if (preg_match('/^([^\/]*)(?:\/(\d{1,2}))?(?:\/\/(\d{1,3}))?$/', $value, $m, PREG_UNMATCHED_AS_NULL) === 1) {
            if ($m[1] !== '') {
                $target = strtolower($m[1]);
            }
            if ($m[2] !== null) {
                $cidr4 = (int) $m[2];
            }
            if ($m[3] !== null) {
                $cidr6 = (int) $m[3];
            }
        }

        return [$target, $cidr4, $cidr6];
    }

    public static function cidrMatch(string $ip, string $cidr): bool
    {
        [$network, $bits] = array_pad(explode('/', $cidr, 2), 2, null);

        $ipBin = @inet_pton($ip);
        $netBin = @inet_pton((string) $network);

        if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin)) {
            return false;
        }

        $maxBits = strlen($ipBin) * 8;
        $bits = $bits === null || $bits === '' ? $maxBits : (int) $bits;
        if ($bits < 0 || $bits > $maxBits) {
            return false;
        }

        $bytes = intdiv($bits, 8);
        $remainder = $bits % 8;

        if (substr($ipBin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
            return false;
        }

        if ($remainder === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainder)) & 0xFF;

        return (ord($ipBin[$bytes]) & $mask) === (ord($netBin[$bytes]) & $mask);
    }

    private static function qualifierResult(string $qualifier): string
    {
        return match ($qualifier) {
            '-' => self::FAIL,
            '~' => self::SOFTFAIL,
            '?' => self::NEUTRAL,
            default => self::PASS,
        };
    }
}
