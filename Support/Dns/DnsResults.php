<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Dns;

use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Rules;

/**
 * Collected DNS answers plus the server side facts (key files, port 25 test).
 *
 * Evaluators ask for answers with get(); when an answer has not been fetched
 * yet, get() returns null and remembers the query, so the caller can fetch the
 * missing answers from the server and evaluate again.
 */
final class DnsResults
{
    public const TYPES = ['A', 'AAAA', 'MX', 'TXT', 'PTR'];

    /** @var array<string, DnsAnswer> */
    private array $answers = [];

    /** @var array<string, string|null> "domain selector" => key file contents (null when missing) */
    private array $keyFiles = [];

    /** @var array{rc: int, output: string}|null */
    private ?array $port25 = null;

    /** @var array<string, array{type: string, name: string}> */
    private array $missing = [];

    public function get(string $type, string $name): ?DnsAnswer
    {
        $key = self::key($type, $name);

        if (array_key_exists($key, $this->answers)) {
            return $this->answers[$key];
        }

        $this->missing[$key] = ['type' => strtoupper($type), 'name' => strtolower(rtrim($name, '.'))];

        return null;
    }

    public function put(string $type, string $name, DnsAnswer $answer): void
    {
        $key = self::key($type, $name);
        $this->answers[$key] = $answer;
        unset($this->missing[$key]);
    }

    public function has(string $type, string $name): bool
    {
        return array_key_exists(self::key($type, $name), $this->answers);
    }

    public function putKeyFile(string $domain, string $selector, ?string $contents): void
    {
        $this->keyFiles[$domain.' '.$selector] = $contents;
    }

    public function hasKeyFile(string $domain, string $selector): bool
    {
        return array_key_exists($domain.' '.$selector, $this->keyFiles);
    }

    public function keyFile(string $domain, string $selector): ?string
    {
        return $this->keyFiles[$domain.' '.$selector] ?? null;
    }

    public function putPort25(int $rc, string $output): void
    {
        $this->port25 = ['rc' => $rc, 'output' => $output];
    }

    /**
     * @return array{rc: int, output: string}|null
     */
    public function port25(): ?array
    {
        return $this->port25;
    }

    /**
     * Queries that were asked for but not answered yet. Names that are not
     * valid hostnames (for example SPF macros) are never queried.
     *
     * @return array<int, array{type: string, name: string}>
     */
    public function missing(): array
    {
        return array_values(array_filter(
            $this->missing,
            fn (array $q) => in_array($q['type'], self::TYPES, true)
                && ($q['type'] === 'PTR' ? filter_var($q['name'], FILTER_VALIDATE_IP) !== false : self::isQueryableName($q['name']))
        ));
    }

    public function clearMissing(): void
    {
        $this->missing = [];
    }

    /**
     * Names may contain underscores (_dmarc, _domainkey), which Rules::isDomain() rejects.
     */
    public static function isQueryableName(string $name): bool
    {
        $name = strtolower($name);
        $labels = explode('.', $name);
        $first = $labels[0];

        if (str_starts_with($first, '_')) {
            $rest = implode('.', array_slice($labels, 1));
            $rest = preg_replace('/^(?:_[a-z0-9-]{1,62}\.)+/', '', $rest) ?? $rest;

            return preg_match('/^_[a-z0-9-]{1,62}$/', $first) === 1 && Rules::isDomain($rest);
        }

        // DKIM record names: selector._domainkey.domain
        if (preg_match('/^([a-z0-9-]+)\._domainkey\.(.+)$/', $name, $m) === 1) {
            return Rules::isSelector($m[1]) && Rules::isDomain($m[2]);
        }

        return Rules::isDomain($name);
    }

    private static function key(string $type, string $name): string
    {
        return strtoupper($type).' '.strtolower(rtrim($name, '.'));
    }
}
