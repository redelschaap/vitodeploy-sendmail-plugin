<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support;

/**
 * Builds the copy-ready DNS records per domain, using the stored keys and the
 * facts (existing SPF/DMARC records) of the last DNS check.
 */
final class DnsInstructions
{
    public function __construct(private readonly MailState $state) {}

    /**
     * Guide steps (title, description, code) for one domain.
     *
     * @return array<int, array{title: string, description?: string, code?: string}>
     */
    public function domainSteps(string $domain): array
    {
        $steps = [];

        foreach ($this->state->keys($domain) as $key) {
            array_push($steps, ...$this->dkimSteps($domain, $key));
        }

        $steps[] = $this->spfStep($domain);
        array_push($steps, ...$this->dmarcSteps($domain));

        return $steps;
    }

    /**
     * Guide steps for records that belong to the server rather than a domain.
     *
     * @return array<int, array{title: string, description?: string, code?: string}>
     */
    public function serverSteps(): array
    {
        $hostname = $this->state->myhostname() ?? 'mail.example.com';
        $ipv4 = $this->state->ipv4();
        $ipv6 = $this->state->ipv6();
        $steps = [];

        $addressRecords = "$hostname.  A     $ipv4";
        if ($ipv6 !== null) {
            $addressRecords .= "\n$hostname.  AAAA  $ipv6";
        }

        $steps[] = [
            'title' => 'A'.($ipv6 !== null ? '/AAAA' : '').' record for myhostname',
            'description' => "Postfix introduces itself as $hostname. That name must resolve to the IP address of this server. Add this record in the DNS zone that $hostname belongs to.",
            'code' => $addressRecords,
        ];

        $ptr = "$ipv4  →  $hostname";
        if ($ipv6 !== null) {
            $ptr .= "\n$ipv6  →  $hostname";
        }

        $steps[] = [
            'title' => 'Reverse DNS (PTR)',
            'description' => "The IP address must point back to $hostname. Reverse DNS is not part of your DNS zone: set it in the control panel of your hosting provider (often called \"Reverse DNS\" or \"rDNS\" on the server or IP page), or ask their support.",
            'code' => $ptr,
        ];

        return $steps;
    }

    /**
     * @param  array<string, mixed>  $key
     * @return array<int, array{title: string, description?: string, code?: string}>
     */
    private function dkimSteps(string $domain, array $key): array
    {
        $selector = (string) $key['selector'];
        $name = Dkim::recordName($selector, $domain);
        $record = (string) ($key['record'] ?? '');

        $status = match ($key['status']) {
            MailState::KEY_PENDING => ' (new key, not active yet)',
            MailState::KEY_RETIRED => ' (old key)',
            default => '',
        };

        if ($key['status'] === MailState::KEY_RETIRED) {
            return [[
                'title' => "DKIM $selector$status",
                'description' => "This key no longer signs mail. Keep its TXT record at $name for a few days so mail that is still underway can be verified, then delete the record and delete this key under \"Delete DKIM key\".",
                'code' => $name,
            ]];
        }

        $intro = $key['status'] === MailState::KEY_PENDING
            ? 'Publish this record, wait until "Check DNS records" reports it as OK, then use "Activate DKIM key". '
            : '';

        return [
            [
                'title' => "DKIM$status: record name (type TXT)",
                'description' => $intro.'Create a TXT record with this name. '.self::relativeHint("$selector._domainkey", $domain),
                'code' => $name,
            ],
            [
                'title' => "DKIM$status: record value",
                'description' => 'Paste this as the value of the TXT record. Most DNS panels split long values themselves.',
                'code' => $record,
            ],
            [
                'title' => "DKIM$status: value split into strings of 255 characters",
                'description' => 'Use this notation instead if your DNS panel or zone file needs TXT values of at most 255 characters per string.',
                'code' => Txt::quoted($record),
            ],
        ];
    }

    /**
     * @return array{title: string, description?: string, code?: string}
     */
    private function spfStep(string $domain): array
    {
        $mechanisms = array_map(fn (string $ip) => Spf::ipMechanism($ip), array_values(array_filter([$this->state->ipv4(), $this->state->ipv6()])));
        $mechanismText = implode(' ', $mechanisms);
        $fact = $this->state->dnsCheck()['facts']['spf'][$domain] ?? null;
        $title = "SPF: TXT record on $domain";
        $warning = ' A domain may have only one SPF record: never add a second record that starts with v=spf1.';

        if ($fact === null) {
            return [
                'title' => $title,
                'description' => "If $domain has no SPF record yet, add this TXT record. If it already has one (a TXT record starting with v=spf1), do not add this one: add \"$mechanismText\" to the existing record before the \"all\" at the end. Run \"Check DNS records\" to get a ready-made proposal.".$warning,
                'code' => Spf::newRecord($mechanisms),
            ];
        }

        $records = $fact['records'] ?? [];

        if ($fact['ok'] ?? false) {
            return [
                'title' => $title,
                'description' => 'The current SPF record already authorizes this server. No change needed.',
                'code' => (string) ($records[0] ?? ''),
            ];
        }

        if ($records === []) {
            return [
                'title' => $title,
                'description' => "$domain has no SPF record. Add this TXT record.".$warning,
                'code' => (string) $fact['proposal'],
            ];
        }

        if (count($records) > 1) {
            return [
                'title' => $title,
                'description' => "$domain has ".count($records).' SPF records, which makes SPF fail everywhere. Merge them into a single record that also contains "'.$mechanismText.'", and delete the others. A starting point based on the first record:',
                'code' => (string) $fact['proposal'],
            ];
        }

        return [
            'title' => $title,
            'description' => "Replace the existing SPF record of $domain with this version, which adds this server. Edit the existing record instead of adding a new one.".$warning."\n\nCurrent record: ".$records[0],
            'code' => (string) $fact['proposal'],
        ];
    }

    /**
     * @return array<int, array{title: string, description?: string, code?: string}>
     */
    private function dmarcSteps(string $domain): array
    {
        $name = Dmarc::recordName($domain);
        $check = $this->state->dnsCheck();
        $checked = $check !== null && array_key_exists($domain, $check['facts']['dmarc'] ?? []);
        $existing = $check['facts']['dmarc'][$domain] ?? null;

        if ($existing !== null) {
            return [[
                'title' => "DMARC: TXT record on $name",
                'description' => 'A DMARC record already exists. Leave it as it is; this plugin does not change it.',
                'code' => (string) $existing,
            ]];
        }

        return [
            [
                'title' => 'DMARC: record name (type TXT)',
                'description' => ($checked ? "$domain has no DMARC record yet. " : "Only add this when $domain has no DMARC record yet; \"Check DNS records\" tells you. ")
                    .self::relativeHint('_dmarc', $domain),
                'code' => $name,
            ],
            [
                'title' => 'DMARC: record value',
                'description' => 'p=none only collects reports and does not affect delivery. Replace the rua address with a mailbox you read (or a DMARC report service). Tighten the policy to quarantine or reject once SPF and DKIM pass.',
                'code' => Dmarc::proposal($domain),
            ],
        ];
    }

    /**
     * DNS panels usually append the zone name to the record name.
     */
    private static function relativeHint(string $prefix, string $domain): string
    {
        $hint = "If your DNS panel appends the zone name automatically, enter only \"$prefix\"";

        if (substr_count($domain, '.') > 1) {
            $sub = substr($domain, 0, (int) strpos($domain, '.'));
            $hint .= " followed by the subdomain part when your zone is a parent domain (for example \"$prefix.$sub\")";
        }

        return $hint.'.';
    }
}
