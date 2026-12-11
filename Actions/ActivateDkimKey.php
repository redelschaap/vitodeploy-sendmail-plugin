<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions;

use App\DTOs\DynamicField;
use App\DTOs\DynamicForm;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Dkim;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Dns\DnsCheck;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Dns\DnsChecker;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\MailState;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Script;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Step 2 of a rotation: sign with the new key; the old key is retired.
 */
class ActivateDkimKey extends MailAction
{
    public function name(): string
    {
        return 'Activate DKIM key';
    }

    public function active(): bool
    {
        return parent::active() && $this->pendingOptions(MailState::for($this->server)) !== [];
    }

    public function form(): ?DynamicForm
    {
        $options = $this->pendingOptions(MailState::for($this->server));

        return DynamicForm::make([
            DynamicField::make('activate_info')
                ->alert()
                ->description('Switches signing to the new key. Before switching, its TXT record is looked up via 1.1.1.1 and compared with the key on this server. Keep the record of the old key for a few days, then delete the old key.'),
            DynamicField::make('key')
                ->select()
                ->label('New key')
                ->options($options)
                ->default($options[0] ?? null),
            DynamicField::make('skip_dns_check')
                ->checkbox()
                ->label('Activate even if the DNS record is not found or does not match')
                ->default(false),
        ]);
    }

    public function handle(Request $request): void
    {
        $state = $this->state();

        Validator::make($request->all(), [
            'key' => ['required', 'string', Rule::in($this->pendingOptions($state))],
            'skip_dns_check' => ['nullable', 'boolean'],
        ], [
            'key.in' => 'Choose a key that is waiting to be activated.',
        ])->validate();

        [$domain, $selector] = $this->parseKeyOption($state, (string) $request->input('key'));

        if (! $request->boolean('skip_dns_check')) {
            $report = null;
            $ok = $this->remote($request, function () use (&$report, $state, $domain, $selector): void {
                $report = (new DnsChecker($state))->run([$domain => [$state->key($domain, $selector)]], onlyDkim: true);
            });
            if (! $ok) {
                return;
            }

            $result = $report['results'][0] ?? null;
            if ($result === null || $result['status'] !== DnsCheck::OK) {
                throw ValidationException::withMessages([
                    'key' => ($result['message'] ?? 'The DNS record could not be checked.').' Publish the record first, or tick the box to activate anyway.',
                ]);
            }
        }

        $ok = $this->remote($request, fn () => $this->server->ssh()->exec(
            Script::view('dkim-activate', ['domain' => $domain, 'selector' => $selector]),
            'sendmail-dkim-activate'
        ));

        if (! $ok) {
            return;
        }

        $state->activateKey($domain, $selector);

        $request->session()->flash('success', "Mail from $domain is now signed with $selector. Keep the old DNS record for a few days, then delete the old key.");
    }

    /**
     * @return array<int, string>
     */
    private function pendingOptions(?MailState $state): array
    {
        if ($state === null) {
            return [];
        }

        $options = [];
        foreach ($state->domains() as $domain => $keys) {
            foreach ($keys as $key) {
                if ($key['status'] === MailState::KEY_PENDING) {
                    $options[] = Dkim::recordName($key['selector'], $domain);
                }
            }
        }

        return $options;
    }
}
