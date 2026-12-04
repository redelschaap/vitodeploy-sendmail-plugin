<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions;

use App\DTOs\DynamicField;
use App\DTOs\DynamicForm;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Forms;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\MailState;
use Illuminate\Http\Request;

/**
 * Shows the results of the last DNS check; submitting runs a new one.
 */
class CheckDns extends MailAction
{
    use RunsDnsCheck;

    public const INFO = 'Checks DKIM, SPF and DMARC per domain, the hostname, reverse DNS and outgoing port 25. The lookups run on this server against the public resolver 1.1.1.1, so caches on the Vito host play no role. DNS changes can take a while to propagate.';

    public function name(): string
    {
        return 'Check DNS';
    }

    public function form(): ?DynamicForm
    {
        $state = MailState::for($this->server);

        return DynamicForm::make([
            DynamicField::make('check_info')
                ->alert()
                ->description(self::INFO),
            ...($state === null ? [] : Forms::dnsCheckResults($state)),
        ]);
    }

    public function handle(Request $request): void
    {
        $this->runDnsCheck($request, $this->state());
    }
}
