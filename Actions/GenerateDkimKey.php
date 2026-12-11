<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions;

use App\DTOs\DynamicField;
use App\DTOs\DynamicForm;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\MailState;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Rules;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class GenerateDkimKey extends MailAction
{
    use GeneratesDkimKeys;

    public function name(): string
    {
        return 'Generate DKIM key';
    }

    public function form(): ?DynamicForm
    {
        return DynamicForm::make([
            DynamicField::make('dkim_info')
                ->alert()
                ->description('Creates a 2048-bit DKIM key on this server for a sender domain and starts signing mail from that domain. Each server gets its own selector and key. Publish the TXT record shown under "Check DNS records" afterwards.'),
            DynamicField::make('domain')
                ->text()
                ->label('Domain')
                ->placeholder('example.com')
                ->description('The domain in the From address of your mail, for example the domain of MAIL_FROM_ADDRESS.'),
            DynamicField::make('selector')
                ->text()
                ->label('Selector')
                ->default(Rules::defaultSelector($this->server->name))
                ->description('Lowercase letters, digits and hyphens. The DKIM record is published at <selector>._domainkey.<domain>.'),
        ]);
    }

    public function handle(Request $request): void
    {
        $state = $this->state();

        $input = [
            'domain' => Rules::normalizeDomain($request->input('domain')),
            'selector' => strtolower(trim((string) $request->input('selector'))),
        ];

        Validator::make($input, [
            'domain' => [
                ...Rules::domain(),
                function (string $attribute, mixed $value, Closure $fail) use ($state): void {
                    foreach ($state->keys((string) $value) as $key) {
                        if ($key['status'] === MailState::KEY_ACTIVE) {
                            $fail('This domain already has an active DKIM key on this server. Use "Rotate DKIM key" to replace it.');

                            return;
                        }
                        if ($key['status'] === MailState::KEY_PENDING) {
                            $fail("This domain has a new key ({$key['selector']}) waiting to be activated. Use \"Activate DKIM key\" or delete it first.");

                            return;
                        }
                    }
                },
            ],
            'selector' => [
                ...Rules::selector(),
                function (string $attribute, mixed $value, Closure $fail) use ($state, $input): void {
                    if ($state->key($input['domain'], (string) $value) !== null) {
                        $fail('This selector is already used for this domain. Choose a new one.');
                    }
                },
            ],
        ], [
            'domain.regex' => 'Enter a domain name such as example.com (IDNs in punycode, without trailing dot).',
            'selector.regex' => 'The selector may only contain lowercase letters, digits and hyphens, and cannot start or end with a hyphen.',
        ])->validate();

        if (! $this->generateKey($request, $state, $input['domain'], $input['selector'], activate: true)) {
            return;
        }

        $request->session()->flash('success', "DKIM key {$input['selector']} for {$input['domain']} created. Add the DNS records shown under \"Check DNS records\".");
    }
}
