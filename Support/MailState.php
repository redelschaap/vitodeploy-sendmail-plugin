<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support;

use App\Enums\IpAddressFamily;
use App\Enums\IpAddressType;
use App\Enums\ServiceStatus;
use App\Models\Server;
use App\Models\Service;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Services\Postfix;
use Illuminate\Support\Facades\DB;

/**
 * Typed access to the plugin data stored in the Postfix service's type_data.
 *
 * type_data layout:
 *   myhostname: string|null
 *   inet_protocols: "ipv4" | "all"
 *   domains: { "<domain>": { keys: [ {selector, status, public_key, record, created_at, activated_at} ] } }
 *   dns_check: { checked_at, results: [...], facts: {...} }
 *   last_test_mail: { sent_at, from, to, status, summary, log }
 *
 * Writes always merge into the current type_data inside a row lock, so data
 * this class does not know about is preserved.
 */
final class MailState
{
    public const KEY_ACTIVE = 'active';

    public const KEY_PENDING = 'pending';

    public const KEY_RETIRED = 'retired';

    public function __construct(public readonly Service $service) {}

    public static function service(Server $server): ?Service
    {
        /** @var ?Service $service */
        $service = $server->services()->where('name', Postfix::id())->first();

        return $service;
    }

    public static function for(Server $server): ?self
    {
        $service = self::service($server);

        return $service ? new self($service) : null;
    }

    /**
     * Whether the actions of the mail feature can be used on this server.
     * Called on every page load of the Features page, so it must not do SSH.
     */
    public static function isReady(Server $server): bool
    {
        return self::service($server)?->status === ServiceStatus::READY;
    }

    public function server(): Server
    {
        return $this->service->server;
    }

    /**
     * @return array<string, mixed>
     */
    public function data(): array
    {
        return $this->service->type_data ?? [];
    }

    public function myhostname(): ?string
    {
        $hostname = $this->data()['myhostname'] ?? null;

        return is_string($hostname) && $hostname !== '' ? $hostname : null;
    }

    public function inetProtocols(): string
    {
        return ($this->data()['inet_protocols'] ?? 'ipv4') === 'all' ? 'all' : 'ipv4';
    }

    public function ipv4(): string
    {
        return (string) $this->server()->ip;
    }

    /**
     * The public IPv6 address, but only when Postfix is allowed to send over IPv6.
     */
    public function ipv6(): ?string
    {
        if ($this->inetProtocols() !== 'all') {
            return null;
        }

        $address = $this->server()->ipAddresses()
            ->where('family', IpAddressFamily::V6)
            ->where('type', IpAddressType::PUBLIC)
            ->orderByDesc('is_primary')
            ->first();

        return $address?->ip;
    }

    /**
     * @return array<string, array<int, array<string, mixed>>> domain => keys
     */
    public function domains(): array
    {
        $domains = [];
        foreach ($this->data()['domains'] ?? [] as $domain => $config) {
            $domains[(string) $domain] = array_values($config['keys'] ?? []);
        }
        ksort($domains);

        return $domains;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function keys(string $domain): array
    {
        return $this->domains()[$domain] ?? [];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function key(string $domain, string $selector): ?array
    {
        foreach ($this->keys($domain) as $key) {
            if ($key['selector'] === $selector) {
                return $key;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function activeKey(string $domain): ?array
    {
        foreach ($this->keys($domain) as $key) {
            if ($key['status'] === self::KEY_ACTIVE) {
                return $key;
            }
        }

        return null;
    }

    /**
     * Domains that have an active (signing) key.
     *
     * @return array<int, string>
     */
    public function signingDomains(): array
    {
        return array_values(array_filter(
            array_keys($this->domains()),
            fn (string $domain) => $this->activeKey($domain) !== null
        ));
    }

    public function hasKeys(): bool
    {
        foreach ($this->domains() as $keys) {
            if ($keys !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * "domain|selector" => "selector (domain, status)" for select fields.
     *
     * @return array<int, string>
     */
    public function keyOptions(?callable $filter = null): array
    {
        $options = [];
        foreach ($this->domains() as $domain => $keys) {
            foreach ($keys as $key) {
                if ($filter === null || $filter($key, $domain)) {
                    $options[] = $domain.'|'.$key['selector'];
                }
            }
        }

        return $options;
    }

    public function setSettings(string $myhostname, string $inetProtocols): void
    {
        $this->update(function (array $data) use ($myhostname, $inetProtocols): array {
            $data['myhostname'] = $myhostname;
            $data['inet_protocols'] = $inetProtocols;

            return $data;
        });
    }

    public function setMyhostname(?string $myhostname): void
    {
        $this->update(function (array $data) use ($myhostname): array {
            $data['myhostname'] = $myhostname;

            return $data;
        });
    }

    public function addKey(string $domain, string $selector, string $record, string $status): void
    {
        $this->update(function (array $data) use ($domain, $selector, $record, $status): array {
            $keys = array_values(array_filter(
                $data['domains'][$domain]['keys'] ?? [],
                fn (array $key) => $key['selector'] !== $selector
            ));

            $keys[] = [
                'selector' => $selector,
                'status' => $status,
                'public_key' => Dkim::publicKey($record),
                'record' => $record,
                'created_at' => now()->toIso8601String(),
                'activated_at' => $status === self::KEY_ACTIVE ? now()->toIso8601String() : null,
            ];

            $data['domains'][$domain]['keys'] = $keys;

            return $data;
        });
    }

    /**
     * Make $selector the signing key of $domain; the previous active key is retired.
     */
    public function activateKey(string $domain, string $selector): void
    {
        $this->update(function (array $data) use ($domain, $selector): array {
            foreach ($data['domains'][$domain]['keys'] ?? [] as $i => $key) {
                if ($key['selector'] === $selector) {
                    $data['domains'][$domain]['keys'][$i]['status'] = self::KEY_ACTIVE;
                    $data['domains'][$domain]['keys'][$i]['activated_at'] = now()->toIso8601String();
                } elseif ($key['status'] === self::KEY_ACTIVE) {
                    $data['domains'][$domain]['keys'][$i]['status'] = self::KEY_RETIRED;
                    $data['domains'][$domain]['keys'][$i]['retired_at'] = now()->toIso8601String();
                }
            }

            return $data;
        });
    }

    public function removeKey(string $domain, string $selector): void
    {
        $this->update(function (array $data) use ($domain, $selector): array {
            $keys = array_values(array_filter(
                $data['domains'][$domain]['keys'] ?? [],
                fn (array $key) => $key['selector'] !== $selector
            ));

            if ($keys === []) {
                unset($data['domains'][$domain]);
            } else {
                $data['domains'][$domain]['keys'] = $keys;
            }

            return $data;
        });
    }

    /**
     * @param  array<string, mixed>  $check
     */
    public function setDnsCheck(array $check): void
    {
        $this->update(function (array $data) use ($check): array {
            $data['dns_check'] = $check;

            return $data;
        });
    }

    /**
     * Store a check that only covered $domains: their results and facts replace
     * the stored ones, the results of other domains are kept, and the server
     * checks (hostname, PTR, port 25) are replaced as they always run.
     *
     * @param  array<string, mixed>  $check
     * @param  array<int, string>  $domains
     */
    public function mergeDnsCheck(array $check, array $domains): void
    {
        $this->update(function (array $data) use ($check, $domains): array {
            $previous = is_array($data['dns_check'] ?? null) ? $data['dns_check'] : ['results' => [], 'facts' => ['spf' => [], 'dmarc' => []]];

            $kept = array_values(array_filter(
                $previous['results'] ?? [],
                fn (array $result) => $result['domain'] !== null && ! in_array($result['domain'], $domains, true)
            ));

            $merged = $check;
            $merged['results'] = array_merge($kept, $check['results']);
            foreach (['spf', 'dmarc'] as $kind) {
                $merged['facts'][$kind] = array_merge($previous['facts'][$kind] ?? [], $check['facts'][$kind] ?? []);
            }

            $data['dns_check'] = $merged;

            return $data;
        });
    }

    /**
     * @return array<string, mixed>|null
     */
    public function dnsCheck(): ?array
    {
        $check = $this->data()['dns_check'] ?? null;

        return is_array($check) ? $check : null;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    public function setLastTestMail(array $result): void
    {
        $this->update(function (array $data) use ($result): array {
            $data['last_test_mail'] = $result;

            return $data;
        });
    }

    /**
     * @return array<string, mixed>|null
     */
    public function lastTestMail(): ?array
    {
        $result = $this->data()['last_test_mail'] ?? null;

        return is_array($result) ? $result : null;
    }

    /**
     * @param  callable(array<string, mixed>): array<string, mixed>  $mutator
     */
    private function update(callable $mutator): void
    {
        DB::transaction(function () use ($mutator): void {
            /** @var Service $fresh */
            $fresh = Service::query()->lockForUpdate()->findOrFail($this->service->id);
            $fresh->type_data = $mutator($fresh->type_data ?? []);
            $fresh->save();

            $this->service->type_data = $fresh->type_data;
        });
    }
}
