<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions;

use App\DTOs\DynamicForm;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Forms;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\MailState;
use Illuminate\Http\Request;

/**
 * Shows the DNS records to create for every domain and the results of the
 * last DNS check; submitting runs a new check.
 */
class CheckDnsRecords extends MailAction
{
    use RunsDnsCheck;

    public function name(): string
    {
        return 'Check DNS records';
    }

    public function form(): ?DynamicForm
    {
        $state = MailState::for($this->server);

        if ($state === null) {
            return null;
        }

        return DynamicForm::make(Forms::dnsRecordsAndCheck($state, array_keys($state->domains())));
    }

    public function handle(Request $request): void
    {
        $this->runDnsCheck($request, $this->state());
    }
}
