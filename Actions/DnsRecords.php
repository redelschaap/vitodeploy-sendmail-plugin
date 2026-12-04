<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions;

use App\DTOs\DynamicField;
use App\DTOs\DynamicForm;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\DnsInstructions;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\MailState;
use Illuminate\Http\Request;

/**
 * Copy-ready DNS records per domain. Submitting refreshes the DNS lookups,
 * so the SPF/DMARC proposals take the current records into account.
 */
class DnsRecords extends MailAction
{
    use RunsDnsCheck;

    public function name(): string
    {
        return 'DNS records';
    }

    public function form(): ?DynamicForm
    {
        $state = MailState::for($this->server);

        if ($state === null) {
            return null;
        }

        $instructions = new DnsInstructions($state);

        $fields = [
            DynamicField::make('records_info')
                ->alert()
                ->description('Open a guide below to copy the records. The SPF and DMARC proposals are based on the last DNS check'
                    .($state->dnsCheck() === null ? ' (none yet)' : '').'; click "DNS records" to look up the current records again.'),
        ];

        if ($state->domains() === []) {
            $fields[] = DynamicField::make('records_none')
                ->alert()
                ->options(['type' => 'warning'])
                ->description('There are no DKIM keys yet. Use "Generate DKIM key" for each domain you send mail from.');
        }

        $i = 0;
        foreach (array_keys($state->domains()) as $domain) {
            $fields[] = DynamicField::make('records_domain_'.$i++)
                ->guide($instructions->domainSteps($domain))
                ->label("DNS records for $domain")
                ->description("DKIM, SPF and DMARC for $domain");
        }

        $fields[] = DynamicField::make('records_server')
            ->guide($instructions->serverSteps())
            ->label('Hostname and reverse DNS')
            ->description('A record for '.($state->myhostname() ?? 'myhostname').' and reverse DNS (PTR) for this server');

        return DynamicForm::make($fields);
    }

    public function handle(Request $request): void
    {
        $this->runDnsCheck($request, $this->state());
    }
}
