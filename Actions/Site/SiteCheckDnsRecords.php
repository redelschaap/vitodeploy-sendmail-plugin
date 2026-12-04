<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions\Site;

use App\DTOs\DynamicForm;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions\RunsDnsCheck;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Forms;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\MailState;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\SiteMail;
use Illuminate\Http\Request;

/**
 * The DNS records and DNS check for the sender domain of this site (plus the
 * server records and checks). The results are merged into the server's.
 */
class SiteCheckDnsRecords extends SiteMailAction
{
    use RunsDnsCheck;

    public function name(): string
    {
        return 'Check DNS records';
    }

    public function form(): ?DynamicForm
    {
        $state = MailState::for($this->site->server);

        if ($state === null) {
            return null;
        }

        $domain = SiteMail::senderDomain($this->site, $state);

        return DynamicForm::make(Forms::dnsRecordsAndCheck($state, [$domain], $domain));
    }

    public function handle(Request $request): void
    {
        $state = $this->state();
        $this->runDnsCheck($request, $state, SiteMail::senderDomain($this->site, $state));
    }
}
