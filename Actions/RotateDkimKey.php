<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions;

use App\DTOs\DynamicField;
use App\DTOs\DynamicForm;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\MailState;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Rules;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Step 1 of a rotation: create a new key with a new selector, without signing
 * with it yet. Step 2 is ActivateDkimKey, after the DNS record is published.
 */
class RotateDkimKey extends MailAction
{
    use GeneratesDkimKeys;

    public function name(): string
    {
        return 'Rotate DKIM key';
    }

    public function active(): bool
    {
        $state = MailState::for($this->server);

        return parent::active() && $state !== null && $state->signingDomains() !== [];
    }

    public function form(): ?DynamicForm
    {
        $state = MailState::for($this->server);
        $domains = $state?->signingDomains() ?? [];

        return DynamicForm::make([
            DynamicField::make('rotate_info')
                ->alert()
                ->description('Rotation takes two steps so no mail is signed with a key that is not in DNS yet: 1) create a new key here, publish its TXT record in "Check DNS records" and wait until the check reports it as OK; 2) use "Activate DKIM key". The old key keeps signing until then.'),
            DynamicField::make('domain')
                ->select()
                ->label('Domain')
                ->options($domains)
                ->default($domains[0] ?? null),
            DynamicField::make('selector')
                ->text()
                ->label('New selector')
                ->default(Rules::defaultSelector($this->server->name).'-'.now()->format('Ym'))
                ->description('Must differ from the selectors already used for this domain.'),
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
                'required',
                Rule::in($state->signingDomains()),
                function (string $attribute, mixed $value, Closure $fail) use ($state): void {
                    foreach ($state->keys((string) $value) as $key) {
                        if ($key['status'] === MailState::KEY_PENDING) {
                            $fail("There is already a new key ({$key['selector']}) waiting to be activated. Activate or delete it first.");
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
            'domain.in' => 'Choose a domain that has an active DKIM key.',
            'selector.regex' => 'The selector may only contain lowercase letters, digits and hyphens, and cannot start or end with a hyphen.',
        ])->validate();

        if (! $this->generateKey($request, $state, $input['domain'], $input['selector'], activate: false)) {
            return;
        }

        $request->session()->flash('success', "New DKIM key {$input['selector']} created for {$input['domain']}. Publish its TXT record, then use \"Activate DKIM key\".");
    }
}
