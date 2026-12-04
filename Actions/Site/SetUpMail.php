<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions\Site;

use App\Actions\Site\UpdateEnv;
use App\DTOs\DynamicField;
use App\DTOs\DynamicForm;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions\GeneratesDkimKeys;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\EnvEditor;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\MailState;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Rules;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Script;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\SiteMail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Chooses the sender address of the site, makes sure its domain has a DKIM key
 * on the server, and shows (or for Laravel, optionally writes) the app settings.
 */
class SetUpMail extends SiteMailAction
{
    use GeneratesDkimKeys;

    public function name(): string
    {
        return 'Set up mail';
    }

    public function form(): ?DynamicForm
    {
        $state = MailState::for($this->site->server);
        $from = SiteMail::sender($this->site, $state);
        $domain = Rules::domainOf($from);
        $hasKey = $state?->activeKey($domain) !== null;

        $fields = [
            DynamicField::make('setup_info')
                ->alert()
                ->description('Postfix on this server signs mail with the DKIM key of the sender domain. The keys belong to the server and are shared by all sites that use the same domain; manage them on the Features page of the server.'),
            DynamicField::make('from')
                ->text()
                ->label('Sender address')
                ->default($from)
                ->description('The From address of mail from this site. Its domain needs an active DKIM key on this server'.($hasKey ? " ($domain has one)." : '.')),
            DynamicField::make('generate_key')
                ->checkbox()
                ->label('Generate a DKIM key when the sender domain has none')
                ->default(! $hasKey),
            DynamicField::make('selector')
                ->text()
                ->label('Selector for a new key')
                ->default(Rules::defaultSelector($this->site->server->name))
                ->description('Only used when a new key is generated.'),
            DynamicField::make('instructions')
                ->guide(SiteMail::instructions($this->site, $from))
                ->label('App settings')
                ->description($this->site->type === 'laravel'
                    ? 'The .env lines for this site, to copy. Or let this action update the .env file below.'
                    : 'How to send mail from this app through sendmail.'),
        ];

        if ($this->site->type === 'laravel') {
            $fields[] = DynamicField::make('update_env')
                ->checkbox()
                ->label('Update the .env file of this site')
                ->default(false)
                ->description('Sets MAIL_MAILER, MAIL_SENDMAIL_PATH and MAIL_FROM_ADDRESS (and MAIL_DRIVER if present). Other lines stay as they are.');
            $fields[] = DynamicField::make('cache_config')
                ->checkbox()
                ->label('Refresh the config cache afterwards (php artisan config:cache, only when the config is cached)')
                ->default(true);
        }

        return DynamicForm::make($fields);
    }

    public function handle(Request $request): void
    {
        $state = $this->state();

        $input = [
            'from' => trim((string) $request->input('from')),
            'selector' => strtolower(trim((string) $request->input('selector'))),
            'generate_key' => $request->boolean('generate_key'),
        ];

        Validator::make($input, ['from' => Rules::email()], [], ['from' => 'sender address'])->validate();

        $from = $input['from'];
        $domain = Rules::domainOf($from);
        $done = [];

        if ($state->activeKey($domain) === null) {
            foreach ($state->keys($domain) as $key) {
                if ($key['status'] === MailState::KEY_PENDING) {
                    throw ValidationException::withMessages([
                        'from' => "$domain has a new DKIM key ({$key['selector']}) that is not active yet. Activate it on the Features page of the server first.",
                    ]);
                }
            }

            if (! $input['generate_key']) {
                throw ValidationException::withMessages([
                    'generate_key' => "$domain has no active DKIM key on this server. Tick the box to generate one, or generate it on the Features page of the server.",
                ]);
            }

            Validator::make($input, ['selector' => Rules::selector()], [
                'selector.regex' => 'The selector may only contain lowercase letters, digits and hyphens, and cannot start or end with a hyphen.',
            ])->validate();

            if ($state->key($domain, $input['selector']) !== null) {
                throw ValidationException::withMessages(['selector' => 'This selector is already used for this domain. Choose a new one.']);
            }

            if (! $this->generateKey($request, $state, $domain, $input['selector'], activate: true)) {
                return;
            }

            $done[] = "generated DKIM key {$input['selector']} for $domain (publish its DNS record, see \"Check DNS records\")";
        }

        SiteMail::storeSender($this->site, $from);
        $done[] = "sender set to $from";

        if ($this->site->type === 'laravel' && $request->boolean('update_env')) {
            $updated = $this->updateEnv($request, $from);
            if ($updated === null) {
                return;
            }
            $done[] = $updated;
        }

        $request->session()->flash('success', 'Mail set up: '.implode('; ', $done).'.');
    }

    /**
     * @return string|null what was done, or null when it failed (an error toast is set)
     */
    private function updateEnv(Request $request, string $from): ?string
    {
        $site = $this->site;
        $path = $site->resolveEnvPath();
        $current = '';

        if (! $this->remote($request, function () use (&$current, $site, $path): void {
            $current = $site->server->os()->readFile($path);
        })) {
            return null;
        }

        // Never write a .env we could not read: that would replace the app's configuration.
        if (trim($current) === '') {
            throw ValidationException::withMessages([
                'update_env' => "Could not read $path (missing or empty), so it was not changed. Copy the lines from \"App settings\" instead.",
            ]);
        }

        $new = EnvEditor::apply($current, SiteMail::laravelEnvValues($from), ['MAIL_DRIVER' => 'sendmail']);

        if (trim($new) === trim($current)) {
            return '.env already up to date';
        }

        if (! $this->remote($request, fn () => app(UpdateEnv::class)->update($site, ['env' => $new]))) {
            return null;
        }

        $result = '.env updated';

        if ($request->boolean('cache_config')) {
            $ok = $this->remote($request, fn () => $site->server->ssh($site->user)->exec(
                Script::view('laravel-config-cache', [
                    'path' => $site->path,
                    'php' => $site->php_version ? '/usr/bin/php'.$site->php_version : 'php',
                ]),
                'sendmail-laravel-config-cache',
                $site->id
            ));

            if (! $ok) {
                return null;
            }

            $result .= ' and config cache refreshed (if it was cached)';
        }

        return $result;
    }
}
