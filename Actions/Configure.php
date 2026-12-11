<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions;

use App\DTOs\DynamicField;
use App\DTOs\DynamicForm;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Services\Postfix;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\MailState;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Rules;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class Configure extends MailAction
{
    public function name(): string
    {
        return 'Configure';
    }

    public function form(): ?DynamicForm
    {
        $state = MailState::for($this->server);

        return DynamicForm::make([
            DynamicField::make('settings_info')
                ->alert()
                ->description('Postfix only sends mail from this server (inet_interfaces = loopback-only) and delivers it directly to the receiving mail servers. Changes are applied with postconf -e; other settings in main.cf are left alone.'),
            DynamicField::make('myhostname')
                ->text()
                ->label('Hostname')
                ->default($state?->myhostname() ?? '')
                ->placeholder('mail.example.com')
                ->description('Postfix myhostname: the fully qualified name used in the SMTP greeting. It must resolve to this server, and the reverse DNS of the server IP should point to it.'),
            DynamicField::make('inet_protocols')
                ->select()
                ->label('Send over')
                ->options(['ipv4', 'all'])
                ->default($state?->inetProtocols() ?? 'ipv4')
                ->description('ipv4: only IPv4 (recommended; IPv6 requires its own reverse DNS and SPF entry). all: IPv4 and IPv6.'),
        ]);
    }

    public function handle(Request $request): void
    {
        $state = $this->state();

        $input = $request->all();
        $input['myhostname'] = Rules::normalizeDomain($input['myhostname'] ?? '');

        Validator::make($input, [
            'myhostname' => Rules::hostname(),
            'inet_protocols' => ['required', Rule::in(['ipv4', 'all'])],
        ], [
            'myhostname.regex' => 'Enter a fully qualified hostname such as mail.example.com.',
        ])->validate();

        $previous = [$state->myhostname(), $state->inetProtocols()];
        $state->setSettings($input['myhostname'], $input['inet_protocols']);

        /** @var Postfix $handler */
        $handler = $state->service->handler();

        $ok = $this->remote($request, fn () => $handler->configure());

        if (! $ok) {
            $state->setSettings((string) $previous[0], $previous[1]);

            return;
        }

        $request->session()->flash('success', 'Postfix settings updated. Run "Check DNS records" to verify the hostname and reverse DNS.');
    }
}
