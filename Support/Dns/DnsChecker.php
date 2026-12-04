<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Dns;

use App\Exceptions\SSHError;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\MailState;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Script;

/**
 * Runs the DNS check: fetches answers from the server in rounds (SPF includes
 * and PTR forward lookups need the answers of the previous round) and
 * evaluates them with DnsCheck.
 */
final class DnsChecker
{
    private const MAX_ROUNDS = 4;

    public function __construct(private readonly MailState $state) {}

    /**
     * @param  array<string, array<int, array<string, mixed>>>|null  $domains  limit the check to these domains/keys
     * @return array{checked_at: string, ipv4: string, ipv6: ?string, myhostname: ?string, results: array<int, array<string, mixed>>, facts: array<string, mixed>}
     *
     * @throws SSHError
     */
    public function run(?array $domains = null, bool $onlyDkim = false): array
    {
        $domains ??= $this->state->domains();

        $check = new DnsCheck(
            $this->checkDomains($domains),
            $this->state->ipv4(),
            $this->state->ipv6(),
            $this->state->myhostname(),
            $onlyDkim,
        );

        $dns = new DnsResults;
        $check->evaluate($dns);

        $keyFiles = [];
        foreach ($domains as $domain => $keys) {
            foreach ($keys as $key) {
                $keyFiles[] = [$domain, $key['selector']];
            }
        }

        for ($round = 0; $round < self::MAX_ROUNDS; $round++) {
            $queries = $dns->missing();
            if ($round > 0 && $queries === []) {
                break;
            }
            $dns->clearMissing();

            $output = $this->state->server()->ssh()->exec(
                Script::view('dns-lookup', [
                    'queries' => array_map(fn (array $q) => [$q['type'], $q['name']], $queries),
                    'keyFiles' => $round === 0 ? $keyFiles : [],
                    'port25' => $round === 0 && ! $onlyDkim,
                    'ipv4Only' => $this->state->inetProtocols() === 'ipv4',
                ]),
                'sendmail-dns-check'
            );

            DnsOutputParser::parse($output, $dns);

            // Never ask for the same name twice, even if the script did not answer it.
            foreach ($queries as $query) {
                if (! $dns->has($query['type'], $query['name'])) {
                    $dns->put($query['type'], $query['name'], DnsAnswer::failed('the lookup returned no result'));
                }
            }

            $check->evaluate($dns);
        }

        $report = $check->evaluate($dns, final: true);

        return [
            'checked_at' => now()->toIso8601String(),
            'ipv4' => $this->state->ipv4(),
            'ipv6' => $this->state->ipv6(),
            'myhostname' => $this->state->myhostname(),
            ...$report,
        ];
    }

    /**
     * @param  array<string, array<int, array<string, mixed>>>  $domains
     * @return array<string, array<int, array{selector: string, status: string, public_key: ?string}>>
     */
    private function checkDomains(array $domains): array
    {
        $result = [];
        foreach ($domains as $domain => $keys) {
            $result[$domain] = array_map(fn (array $key) => [
                'selector' => (string) $key['selector'],
                'status' => (string) $key['status'],
                'public_key' => $key['public_key'] ?? null,
            ], $keys);
        }

        return $result;
    }
}
