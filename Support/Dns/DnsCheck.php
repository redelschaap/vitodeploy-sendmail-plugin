<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Dns;

use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Dkim;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Dmarc;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Rules;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Spf;

/**
 * Turns DNS answers into a report with OK / warning / error per check.
 *
 * This class does no I/O: every answer comes from DnsResults. When an answer is
 * missing, the check is reported as "pending" and DnsResults::missing() lists
 * what to fetch before evaluating again.
 */
final class DnsCheck
{
    public const OK = 'ok';

    public const WARNING = 'warning';

    public const ERROR = 'error';

    public const PENDING = 'pending';

    /**
     * @param  array<string, array<int, array{selector: string, status: string, public_key?: ?string}>>  $domains  domain => keys
     */
    public function __construct(
        private readonly array $domains,
        private readonly string $ipv4,
        private readonly ?string $ipv6,
        private readonly ?string $myhostname,
        private readonly bool $onlyDkim = false,
    ) {}

    /**
     * @return array{results: array<int, array<string, mixed>>, facts: array<string, mixed>}
     */
    public function evaluate(DnsResults $dns, bool $final = false): array
    {
        $results = [];
        $facts = ['spf' => [], 'dmarc' => []];

        foreach ($this->domains as $domain => $keys) {
            foreach ($keys as $key) {
                if (in_array($key['status'], ['active', 'pending'], true)) {
                    $results[] = $this->dkim($dns, $domain, $key);
                }
            }

            if ($this->onlyDkim) {
                continue;
            }

            [$spfResult, $facts['spf'][$domain]] = $this->spf($dns, $domain);
            $results[] = $spfResult;

            [$dmarcResult, $facts['dmarc'][$domain]] = $this->dmarc($dns, $domain);
            $results[] = $dmarcResult;
        }

        if (! $this->onlyDkim) {
            array_push($results, ...$this->hostname($dns));
            array_push($results, ...$this->ptr($dns));

            $port25 = $this->port25($dns);
            if ($port25 !== null) {
                $results[] = $port25;
            }
        }

        if ($final) {
            foreach ($results as $i => $result) {
                if ($result['status'] === self::PENDING) {
                    $results[$i]['status'] = self::WARNING;
                    $results[$i]['message'] = 'The DNS lookups for this check did not complete. Try again later.';
                }
            }
        }

        return ['results' => $results, 'facts' => $facts];
    }

    /**
     * Server IPs that must be covered by SPF and PTR.
     *
     * @return array<int, string>
     */
    public function ips(): array
    {
        return array_values(array_filter([$this->ipv4, $this->ipv6]));
    }

    /**
     * @param  array{selector: string, status: string, public_key?: ?string}  $key
     * @return array<string, mixed>
     */
    private function dkim(DnsResults $dns, string $domain, array $key): array
    {
        $selector = $key['selector'];
        $name = Dkim::recordName($selector, $domain);
        $pending = $key['status'] === 'pending';
        $result = self::result($domain, 'dkim', "DKIM ($selector".($pending ? ', not active yet' : '').')');

        // The key on the server is the reference; fall back to the stored key.
        $serverKey = $key['public_key'] ?? null;
        if ($dns->hasKeyFile($domain, $selector)) {
            $file = $dns->keyFile($domain, $selector);
            if ($file === null) {
                return [...$result, 'status' => self::ERROR, 'message' => "The key file /etc/opendkim/keys/$domain/$selector.txt is missing on the server. Delete this key and generate a new one."];
            }
            $parsed = Dkim::parseKeyFile($file);
            $serverKey = $parsed === null ? null : Dkim::publicKey($parsed);
        }

        $answer = $dns->get('TXT', $name);
        if ($answer === null) {
            return [...$result, 'status' => self::PENDING, 'message' => 'Waiting for DNS lookup.'];
        }
        if ($answer->failed) {
            return [...$result, 'status' => self::WARNING, 'message' => "The lookup of $name failed: {$answer->error}"];
        }

        $records = array_values(array_filter($answer->records, fn (string $r) => Dkim::isDkimRecord($r)));

        if ($records === []) {
            return [...$result,
                'status' => $pending ? self::WARNING : self::ERROR,
                'message' => $pending
                    ? "No TXT record found at $name yet. Publish it (see the guide under \"Check DNS records\") before you activate this key."
                    : "No DKIM TXT record found at $name. Receivers cannot verify the signature, so DKIM fails. Add the record shown under \"Check DNS records\".",
            ];
        }

        if (count($records) > 1) {
            return [...$result, 'status' => self::ERROR, 'message' => 'There are '.count($records)." DKIM records at $name. Keep only one."];
        }

        $dnsKey = Dkim::publicKey($records[0]);

        if ($dnsKey === '') {
            return [...$result, 'status' => self::ERROR, 'message' => "The DKIM record at $name has an empty p= tag, which means the key is revoked."];
        }

        if ($serverKey === null || $serverKey === '') {
            return [...$result, 'status' => self::WARNING, 'message' => 'The public key on the server could not be read, so the DNS record could not be compared.'];
        }

        if ($dnsKey !== $serverKey) {
            return [...$result, 'status' => self::ERROR, 'message' => "The public key in DNS at $name does not match the key on this server. Replace the TXT value with the one shown under DNS records (check for missing characters when the value was split)."];
        }

        return [...$result, 'status' => self::OK, 'message' => $pending
            ? "The record at $name is published and matches. You can activate this key."
            : "The record at $name exists and matches the key on this server."];
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function spf(DnsResults $dns, string $domain): array
    {
        $result = self::result($domain, 'spf', 'SPF');
        $mechanisms = array_map(fn (string $ip) => Spf::ipMechanism($ip), $this->ips());
        $fact = ['records' => [], 'proposal' => Spf::newRecord($mechanisms), 'ok' => false];

        $answer = $dns->get('TXT', $domain);
        if ($answer === null) {
            return [[...$result, 'status' => self::PENDING, 'message' => 'Waiting for DNS lookup.'], $fact];
        }
        if ($answer->failed) {
            return [[...$result, 'status' => self::WARNING, 'message' => "The TXT lookup of $domain failed: {$answer->error}"], $fact];
        }

        $records = Spf::records($answer->records);
        $fact['records'] = $records;

        if ($records === []) {
            return [[...$result,
                'status' => self::ERROR,
                'message' => "$domain has no SPF record, so receivers cannot tell that this server may send for it. Add a TXT record on $domain.",
                'record' => $fact['proposal'],
            ], $fact];
        }

        if (count($records) > 1) {
            $fact['proposal'] = Spf::withMechanisms($records[0], $mechanisms);

            return [[...$result,
                'status' => self::ERROR,
                'message' => "$domain has ".count($records).' SPF records. Only one SPF record per domain is allowed; with more, receivers treat SPF as a permanent error. Merge them into one record and add this server.',
                'record' => implode("\n", $records),
            ], $fact];
        }

        $record = $records[0];
        $fact['proposal'] = Spf::withMechanisms($record, $mechanisms);

        $passed = [];
        $failed = [];
        $unknown = [];
        $notes = [];

        foreach ($this->ips() as $ip) {
            $evaluation = Spf::evaluate($record, $ip, $domain, $dns);
            array_push($notes, ...$evaluation['notes']);

            match ($evaluation['result']) {
                Spf::PENDING => $unknown[$ip] = Spf::PENDING,
                Spf::PASS => $passed[$ip] = $evaluation['via'],
                Spf::UNKNOWN => $unknown[$ip] = Spf::UNKNOWN,
                default => $failed[$ip] = $evaluation['result'],
            };
        }

        if (in_array(Spf::PENDING, $unknown, true)) {
            return [[...$result, 'status' => self::PENDING, 'message' => 'Waiting for DNS lookup.'], $fact];
        }

        $lookupWarning = Spf::lookupCount($record) > 10
            ? ' The record needs more than 10 DNS lookups, which receivers treat as a permanent error.'
            : '';

        if ($failed !== []) {
            $ips = implode(', ', array_keys($failed));

            return [[...$result,
                'status' => self::ERROR,
                'message' => "The SPF record of $domain does not authorize this server ($ips). Add the server to the existing record (do not create a second SPF record).".$lookupWarning,
                'record' => $fact['proposal'],
            ], $fact];
        }

        if ($unknown !== []) {
            $notes = array_values(array_unique($notes));

            return [[...$result,
                'status' => self::WARNING,
                'message' => 'Could not determine with certainty whether the SPF record authorizes this server. '.implode(' ', $notes).' Adding the server IP explicitly removes the doubt.'.$lookupWarning,
                'record' => $fact['proposal'],
            ], $fact];
        }

        $fact['ok'] = true;
        $via = implode(', ', array_unique(array_values($passed)));

        return [[...$result,
            'status' => $lookupWarning === '' ? self::OK : self::WARNING,
            'message' => "The SPF record authorizes this server (via $via).".$lookupWarning,
            'record' => $record,
        ], $fact];
    }

    /**
     * @return array{0: array<string, mixed>, 1: ?string}
     */
    private function dmarc(DnsResults $dns, string $domain): array
    {
        $name = Dmarc::recordName($domain);
        $result = self::result($domain, 'dmarc', 'DMARC');

        $answer = $dns->get('TXT', $name);
        if ($answer === null) {
            return [[...$result, 'status' => self::PENDING, 'message' => 'Waiting for DNS lookup.'], null];
        }
        if ($answer->failed) {
            return [[...$result, 'status' => self::WARNING, 'message' => "The lookup of $name failed: {$answer->error}"], null];
        }

        $records = Dmarc::records($answer->records);

        if ($records === []) {
            return [[...$result,
                'status' => self::WARNING,
                'message' => "No DMARC record at $name. Large mailbox providers expect one. Start with p=none to receive reports without affecting delivery.",
                'record' => Dmarc::proposal($domain),
            ], null];
        }

        if (count($records) > 1) {
            return [[...$result,
                'status' => self::ERROR,
                'message' => 'There are '.count($records)." DMARC records at $name. With more than one, receivers ignore DMARC. Keep only one.",
                'record' => implode("\n", $records),
            ], $records[0]];
        }

        $errors = Dmarc::validate($records[0]);
        if ($errors !== []) {
            return [[...$result,
                'status' => self::ERROR,
                'message' => 'The DMARC record is invalid: '.implode(' ', $errors),
                'record' => $records[0],
            ], $records[0]];
        }

        $policy = Dmarc::policy($records[0]);

        return [[...$result,
            'status' => self::OK,
            'message' => "A valid DMARC record exists (policy p=$policy).".($policy === 'none' ? ' This policy only monitors; consider quarantine or reject once SPF and DKIM pass.' : ''),
            'record' => $records[0],
        ], $records[0]];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function hostname(DnsResults $dns): array
    {
        $result = self::result(null, 'hostname', 'Hostname (myhostname)');
        $hostname = $this->myhostname;

        if ($hostname === null || ! Rules::isHostname($hostname)) {
            return [[...$result,
                'status' => self::ERROR,
                'message' => 'myhostname "'.($hostname ?? '').'" is not a fully qualified domain name. Set it to a name like mail.example.com under Configure; receivers check it in the SMTP greeting.',
            ]];
        }

        $results = [];
        foreach (['A' => $this->ipv4, 'AAAA' => $this->ipv6] as $type => $ip) {
            if ($ip === null) {
                continue;
            }

            $label = self::result(null, 'hostname', "Hostname $type ($hostname)");
            $answer = $dns->get($type, $hostname);

            if ($answer === null) {
                $results[] = [...$label, 'status' => self::PENDING, 'message' => 'Waiting for DNS lookup.'];
            } elseif ($answer->failed) {
                $results[] = [...$label, 'status' => self::WARNING, 'message' => "The $type lookup of $hostname failed: {$answer->error}"];
            } elseif ($answer->records === []) {
                $results[] = [...$label, 'status' => self::ERROR, 'message' => "$hostname has no $type record. Add $type $hostname → $ip."];
            } elseif (! in_array(strtolower($ip), array_map('strtolower', $answer->records), true)) {
                $results[] = [...$label, 'status' => self::ERROR, 'message' => "$hostname resolves to ".implode(', ', $answer->records)." instead of $ip."];
            } else {
                $results[] = [...$label, 'status' => self::OK, 'message' => "$hostname resolves to $ip."];
            }
        }

        return $results;
    }

    /**
     * Forward-confirmed reverse DNS for each server IP.
     *
     * @return array<int, array<string, mixed>>
     */
    private function ptr(DnsResults $dns): array
    {
        $results = [];

        foreach ($this->ips() as $ip) {
            $result = self::result(null, 'ptr', "Reverse DNS ($ip)");
            $answer = $dns->get('PTR', $ip);
            $forwardType = str_contains($ip, ':') ? 'AAAA' : 'A';
            $expected = $this->myhostname ?? 'your mail hostname';

            if ($answer === null) {
                $results[] = [...$result, 'status' => self::PENDING, 'message' => 'Waiting for DNS lookup.'];

                continue;
            }
            if ($answer->failed) {
                $results[] = [...$result, 'status' => self::WARNING, 'message' => "The reverse lookup of $ip failed: {$answer->error}"];

                continue;
            }
            if ($answer->records === []) {
                $results[] = [...$result,
                    'status' => self::ERROR,
                    'message' => "$ip has no reverse DNS (PTR) record. Many receivers reject or spam-filter mail from IPs without one. Set the PTR to $expected in the control panel of your hosting provider (not in your DNS zone).",
                ];

                continue;
            }

            $confirmed = null;
            $pending = false;
            foreach ($answer->records as $name) {
                if (! Rules::isHostname($name)) {
                    continue;
                }
                $forward = $dns->get($forwardType, $name);
                if ($forward === null) {
                    $pending = true;

                    continue;
                }
                if (in_array(strtolower($ip), array_map('strtolower', $forward->records), true)) {
                    $confirmed = $name;
                    break;
                }
            }

            $names = implode(', ', $answer->records);

            if ($confirmed === null && $pending) {
                $results[] = [...$result, 'status' => self::PENDING, 'message' => 'Waiting for DNS lookup.'];
            } elseif ($confirmed === null) {
                $results[] = [...$result,
                    'status' => self::ERROR,
                    'message' => "$ip points to $names, but that name does not resolve back to $ip (not forward-confirmed). Make $expected resolve to $ip and set the PTR to $expected at your hosting provider.",
                ];
            } elseif ($this->myhostname !== null && $confirmed !== strtolower($this->myhostname)) {
                $results[] = [...$result,
                    'status' => self::WARNING,
                    'message' => "$ip points to $confirmed (forward-confirmed), but myhostname is {$this->myhostname}. Make them the same: change the PTR at your hosting provider or change myhostname under Configure.",
                ];
            } else {
                $results[] = [...$result, 'status' => self::OK, 'message' => "$ip points to $confirmed, which resolves back to $ip."];
            }
        }

        return $results;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function port25(DnsResults $dns): ?array
    {
        $port25 = $dns->port25();
        if ($port25 === null) {
            return null;
        }

        $result = self::result(null, 'port25', 'Outgoing port 25');

        if ($port25['rc'] === 0) {
            return [...$result, 'status' => self::OK, 'message' => 'This server can connect to port 25 of other mail servers.'];
        }

        return [...$result,
            'status' => self::ERROR,
            'message' => 'This server cannot connect to port 25 of gmail-smtp-in.l.google.com. Many cloud providers block outgoing port 25 by default; ask your provider to unblock it. Until then no mail can be delivered.'
                .($port25['output'] !== '' ? ' Output: '.str($port25['output'])->limit(300) : ''),
        ];
    }

    /**
     * @return array{domain: ?string, check: string, label: string, status: string, message: string, record: ?string}
     */
    private static function result(?string $domain, string $check, string $label): array
    {
        return ['domain' => $domain, 'check' => $check, 'label' => $label, 'status' => self::PENDING, 'message' => '', 'record' => null];
    }
}
