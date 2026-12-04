<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions\Site;

use App\DTOs\DynamicField;
use App\DTOs\DynamicForm;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions\CheckDns;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions\RunsDnsCheck;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Forms;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\MailState;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\SiteMail;
use Illuminate\Http\Request;

/**
 * The DNS check for the sender domain of this site (plus the server checks).
 */
class SiteCheckDns extends SiteMailAction
{
    use RunsDnsCheck;

    public function name(): string
    {
        return 'Check DNS';
    }

    public function form(): ?DynamicForm
    {
        $state = MailState::for($this->site->server);

        if ($state === null) {
            return null;
        }

        $domain = SiteMail::senderDomain($this->site, $state);

        return DynamicForm::make([
            DynamicField::make('check_info')
                ->alert()
                ->description("Sender domain of this site: $domain. ".CheckDns::INFO),
            ...Forms::dnsCheckResults($state, $domain),
        ]);
    }

    public function handle(Request $request): void
    {
        $state = $this->state();
        $this->runDnsCheck($request, $state, SiteMail::senderDomain($this->site, $state));
    }
}
