<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Dns;

use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Txt;

/**
 * Parses the output of views/ssh/dns-lookup.blade.php.
 *
 * The script prints one section per query:
 *
 *   ::VITO-SENDMAIL Q TXT example.com
 *   "v=spf1 ip4:192.0.2.1 ~all"
 *   ::VITO-SENDMAIL RC 0
 *
 * plus KEYFILE <domain> <selector> and PORT25 sections in the same format.
 * Anything outside a section (for example shell noise) is ignored.
 */
final class DnsOutputParser
{
    public const MARKER = '::VITO-SENDMAIL';

    public static function parse(string $output, ?DnsResults $into = null): DnsResults
    {
        $results = $into ?? new DnsResults;

        $section = null;
        $lines = [];

        foreach (preg_split('/\r\n|\r|\n/', $output) ?: [] as $line) {
            if (! str_starts_with($line, self::MARKER.' ')) {
                if ($section !== null) {
                    $lines[] = $line;
                }

                continue;
            }

            $parts = preg_split('/\s+/', trim(substr($line, strlen(self::MARKER) + 1))) ?: [];
            $kind = $parts[0] ?? '';

            if ($kind === 'RC') {
                if ($section !== null) {
                    self::store($results, $section, (int) ($parts[1] ?? 1), $lines);
                }
                $section = null;
                $lines = [];

                continue;
            }

            if (in_array($kind, ['Q', 'KEYFILE', 'PORT25'], true)) {
                $section = $parts;
                $lines = [];
            }
        }

        return $results;
    }

    /**
     * @param  array<int, string>  $section
     * @param  array<int, string>  $lines
     */
    private static function store(DnsResults $results, array $section, int $rc, array $lines): void
    {
        $kind = $section[0];

        if ($kind === 'PORT25') {
            $results->putPort25($rc, trim(implode("\n", $lines)));

            return;
        }

        if ($kind === 'KEYFILE') {
            if (count($section) < 3) {
                return;
            }
            $contents = trim(implode("\n", $lines));
            $results->putKeyFile($section[1], $section[2], $rc === 0 && $contents !== '' ? $contents : null);

            return;
        }

        if (count($section) < 3) {
            return;
        }

        [$type, $name] = [strtoupper($section[1]), $section[2]];

        $results->put($type, $name, self::answer($type, $rc, $lines));
    }

    /**
     * @param  array<int, string>  $lines
     */
    private static function answer(string $type, int $rc, array $lines): DnsAnswer
    {
        $comments = [];
        $records = [];

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            // dig prints errors (timeouts, SERVFAIL, ...) as ";; ..." comments.
            if (str_starts_with($line, ';')) {
                $comments[] = ltrim($line, '; ');

                continue;
            }

            $record = self::record($type, $line);
            if ($record !== null) {
                $records[] = $record;
            }
        }

        if ($rc !== 0 || ($records === [] && $comments !== [])) {
            return DnsAnswer::failed($comments !== [] ? implode(' ', $comments) : "dig exited with code $rc");
        }

        return new DnsAnswer(array_values(array_unique($records)));
    }

    /**
     * Normalize one line of `dig +short` output. With +short, CNAMEs in the
     * chain are printed as plain names; those are skipped for A/AAAA/TXT/MX.
     */
    private static function record(string $type, string $line): ?string
    {
        return match ($type) {
            'A' => filter_var($line, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ? $line : null,
            'AAAA' => filter_var($line, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? strtolower($line) : null,
            'TXT' => str_starts_with($line, '"') ? Txt::joinQuoted($line) : null,
            'MX' => preg_match('/^\d+\s+(\S+)$/', $line, $m) === 1 ? strtolower(rtrim($m[1], '.')) : null,
            'PTR' => strtolower(rtrim($line, '.')),
            default => $line,
        };
    }
}
