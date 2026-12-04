<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions;

use App\DTOs\DynamicField;
use App\DTOs\DynamicForm;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\MailState;
use Illuminate\Http\Request;

/**
 * Shows the .env lines for Laravel apps on this server.
 */
class LaravelSetup extends MailAction
{
    public function name(): string
    {
        return 'Laravel setup';
    }

    public function form(): ?DynamicForm
    {
        $state = MailState::for($this->server);

        return DynamicForm::make([
            DynamicField::make('laravel_info')
                ->alert()
                ->description(self::fromDomainNotice($state)),
            DynamicField::make('laravel_env')
                ->guide(self::steps($state))
                ->label('Laravel .env')
                ->description('Add these lines to the .env file of each Laravel site on this server.'),
        ]);
    }

    public function handle(Request $request): void
    {
        $request->session()->flash('info', 'Nothing to change on the server. Copy the .env lines from the guide in this dialog.');
    }

    /**
     * @return array<int, array{title: string, description?: string, code?: string}>
     */
    public static function steps(?MailState $state): array
    {
        $domains = $state?->signingDomains() ?? [];
        $from = 'hello@'.($domains[0] ?? 'example.com');

        return [
            [
                'title' => '.env',
                'description' => 'MAIL_SENDMAIL_PATH uses -bs (SMTP over stdin) and -i, which is what Laravel\'s sendmail transport expects.',
                'code' => implode("\n", [
                    'MAIL_MAILER=sendmail',
                    'MAIL_SENDMAIL_PATH="/usr/sbin/sendmail -bs -i"',
                    'MAIL_FROM_ADDRESS="'.$from.'"',
                    'MAIL_FROM_NAME="${APP_NAME}"',
                ]),
            ],
            [
                'title' => 'Apply the change',
                'description' => 'Clear the cached config after changing .env, for example in the deployment script.',
                'code' => 'php artisan config:clear',
            ],
        ];
    }

    public static function fromDomainNotice(?MailState $state): string
    {
        $domains = $state?->signingDomains() ?? [];

        return 'The domain of MAIL_FROM_ADDRESS must be a domain with an active DKIM key on this server ('
            .($domains === [] ? 'none yet, generate one first' : implode(', ', $domains))
            .'). Otherwise the mail is not signed and DKIM/DMARC fail.';
    }
}
