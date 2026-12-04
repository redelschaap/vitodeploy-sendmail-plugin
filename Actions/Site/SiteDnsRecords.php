<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions\Site;

use App\DTOs\DynamicField;
use App\DTOs\DynamicForm;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions\RunsDnsCheck;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\DnsInstructions;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\MailState;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\SiteMail;
use Illuminate\Http\Request;

/**
 * The DNS records for the sender domain of this site. Submitting refreshes the
 * lookups for that domain, so the SPF/DMARC proposals match the current DNS.
 */
class SiteDnsRecords extends SiteMailAction
{
    use RunsDnsCheck;

    public function name(): string
    {
        return 'DNS records';
    }

    public function form(): ?DynamicForm
    {
        $state = MailState::for($this->site->server);

        if ($state === null) {
            return null;
        }

        $domain = SiteMail::senderDomain($this->site, $state);
        $instructions = new DnsInstructions($state);

        $fields = [
            DynamicField::make('records_info')
                ->alert()
                ->description("Records for the sender domain of this site ($domain) and for this server. Click \"DNS records\" to look up the current SPF and DMARC records again."),
        ];

        if ($state->keys($domain) === []) {
            $fields[] = DynamicField::make('records_no_key')
                ->alert()
                ->options(['type' => 'warning'])
                ->description("$domain has no DKIM key on this server yet. Use \"Set up mail\" first.");
        }

        $fields[] = DynamicField::make('records_domain')
            ->guide($instructions->domainSteps($domain))
            ->label("DNS records for $domain")
            ->description("DKIM, SPF and DMARC for $domain");

        $fields[] = DynamicField::make('records_server')
            ->guide($instructions->serverSteps())
            ->label('Hostname and reverse DNS')
            ->description('A record for '.($state->myhostname() ?? 'myhostname').' and reverse DNS (PTR) for this server');

        return DynamicForm::make($fields);
    }

    public function handle(Request $request): void
    {
        $state = $this->state();
        $this->runDnsCheck($request, $state, SiteMail::senderDomain($this->site, $state));
    }
}
