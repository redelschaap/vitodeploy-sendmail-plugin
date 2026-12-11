<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions\Site;

use App\DTOs\DynamicForm;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions\SendsTestMail;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Forms;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\MailState;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\SiteMail;
use Illuminate\Http\Request;

class SiteSendTestMail extends SiteMailAction
{
    use SendsTestMail;

    public function name(): string
    {
        return 'Send test mail';
    }

    public function form(): ?DynamicForm
    {
        $state = MailState::for($this->site->server);

        return DynamicForm::make(Forms::testMail($state, SiteMail::sender($this->site, $state)));
    }

    public function handle(Request $request): void
    {
        $this->sendTestMail($request, $this->state());
    }
}
