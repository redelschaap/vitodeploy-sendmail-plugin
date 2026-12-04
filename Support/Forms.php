<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support;

use App\DTOs\DynamicField;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Dns\DnsCheck;
use Illuminate\Support\Carbon;

/**
 * Form fields shared by the server and site actions. They only read stored
 * data, because Vito builds the forms on every page load.
 */
final class Forms
{
    /**
     * Alerts with the stored DNS check results; with $domain, only that domain's
     * results and the server checks.
     *
     * @return array<int, DynamicField>
     */
    public static function dnsCheckResults(MailState $state, ?string $domain = null): array
    {
        $check = $state->dnsCheck();
        $results = array_values(array_filter(
            $check['results'] ?? [],
            fn (array $result) => $domain === null || $result['domain'] === null || $result['domain'] === $domain
        ));

        $hasDomainResults = $domain === null || collect($results)->contains('domain', $domain);

        if ($check === null || ! $hasDomainResults) {
            return [
                DynamicField::make('check_none')
                    ->alert()
                    ->description('No DNS check has run'.($domain !== null ? " for $domain" : '').' yet. Click "Check DNS" below.'),
            ];
        }

        $fields = [
            DynamicField::make('check_time')
                ->alert()
                ->label('Last check')
                ->description(Carbon::parse($check['checked_at'])->diffForHumans().' ('.$check['checked_at'].'). Click "Check DNS" to run it again.'),
        ];

        foreach ($results as $i => $result) {
            $status = match ($result['status']) {
                DnsCheck::OK => 'OK',
                DnsCheck::WARNING => 'Warning',
                default => 'Error',
            };

            $field = DynamicField::make('check_result_'.$i)
                ->alert()
                ->label(trim(($result['domain'] ?? 'Server').' · '.$result['label'].' · '.$status))
                ->description($result['message'].(! empty($result['record']) && $result['status'] !== DnsCheck::OK ? ' Suggested record: '.$result['record'] : ''));

            if ($result['status'] !== DnsCheck::OK) {
                $field->options(['type' => 'warning']);
            }

            $fields[] = $field;
        }

        return $fields;
    }

    /**
     * Fields of the test mail form.
     *
     * @return array<int, DynamicField>
     */
    public static function testMail(?MailState $state, string $defaultFrom): array
    {
        $domains = $state?->signingDomains() ?? [];

        $fields = [
            DynamicField::make('test_info')
                ->alert()
                ->description('Sends a mail with the sendmail command, the same way apps on this server do. Send it to a Gmail address or to the address shown on mail-tester.com, then open the original message/headers and look for dkim=pass, spf=pass and dmarc=pass.')
                ->link(' Open mail-tester.com', 'https://www.mail-tester.com'),
        ];

        if ($domains === []) {
            $fields[] = DynamicField::make('test_no_domains')
                ->alert()
                ->options(['type' => 'warning'])
                ->description('There is no domain with an active DKIM key yet. Generate a DKIM key first; the sender address must use that domain.');
        }

        $fields[] = DynamicField::make('to')
            ->text()
            ->label('Send to')
            ->placeholder('you@gmail.com');

        $fields[] = DynamicField::make('from')
            ->text()
            ->label('From')
            ->default($defaultFrom)
            ->description('Must use a domain with an active DKIM key on this server: '.($domains === [] ? 'none yet' : implode(', ', $domains)).'.');

        $last = $state?->lastTestMail();
        if ($last !== null) {
            $fields[] = DynamicField::make('test_last')
                ->guide([[
                    'title' => 'Mail log',
                    'description' => "Sent from {$last['from']} to {$last['to']} at {$last['sent_at']}.",
                    'code' => (string) ($last['log'] ?? '') !== '' ? (string) $last['log'] : '(no log lines found)',
                ]])
                ->label('Last test mail')
                ->description('Last test mail: '.$last['summary']);
        }

        return $fields;
    }
}
