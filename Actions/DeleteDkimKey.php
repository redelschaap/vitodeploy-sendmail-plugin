<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions;

use App\DTOs\DynamicField;
use App\DTOs\DynamicForm;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Dkim;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\MailState;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Script;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class DeleteDkimKey extends MailAction
{
    public const ALL = 'All keys on this server';

    public function name(): string
    {
        return 'Delete DKIM key';
    }

    public function active(): bool
    {
        return parent::active() && MailState::for($this->server)?->hasKeys() === true;
    }

    public function form(): ?DynamicForm
    {
        $options = $this->options(MailState::for($this->server));

        return DynamicForm::make([
            DynamicField::make('delete_warning')
                ->alert()
                ->options(['type' => 'warning'])
                ->description('This permanently deletes the private key from the server. Mail from the domain is no longer signed with it, and a deleted key cannot be restored. Remove the matching TXT record from DNS afterwards. Deleting all keys is required before Postfix can be uninstalled.'),
            DynamicField::make('key')
                ->select()
                ->label('Key')
                ->options($options)
                ->default($options[0] ?? null),
            DynamicField::make('confirm')
                ->checkbox()
                ->label('I understand that the private key is deleted permanently')
                ->default(false),
        ]);
    }

    public function handle(Request $request): void
    {
        $state = $this->state();

        Validator::make($request->all(), [
            'key' => ['required', 'string', Rule::in($this->options($state))],
            'confirm' => ['accepted'],
        ], [
            'confirm.accepted' => 'Confirm that you want to delete the key permanently.',
        ])->validate();

        $targets = [];
        if ($request->input('key') === self::ALL) {
            foreach ($state->domains() as $domain => $keys) {
                foreach ($keys as $key) {
                    $targets[] = [$domain, (string) $key['selector']];
                }
            }
        } else {
            $targets[] = $this->parseKeyOption($state, (string) $request->input('key'));
        }

        $deleted = [];
        foreach ($targets as [$domain, $selector]) {
            $ok = $this->remote($request, fn () => $this->server->ssh()->exec(
                Script::view('dkim-delete', ['domain' => $domain, 'selector' => $selector]),
                'sendmail-dkim-delete'
            ));

            if (! $ok) {
                return;
            }

            $state->removeKey($domain, $selector);
            $deleted[] = Dkim::recordName($selector, $domain);
        }

        $request->session()->flash('success', 'Deleted DKIM key(s): '.implode(', ', $deleted).'. Remove the matching TXT record(s) from DNS.');
    }

    /**
     * @return array<int, string>
     */
    private function options(?MailState $state): array
    {
        if ($state === null) {
            return [];
        }

        $options = [];
        foreach ($state->domains() as $domain => $keys) {
            foreach ($keys as $key) {
                $options[] = Dkim::recordName($key['selector'], $domain);
            }
        }

        if (count($options) > 1) {
            $options[] = self::ALL;
        }

        return $options;
    }
}
