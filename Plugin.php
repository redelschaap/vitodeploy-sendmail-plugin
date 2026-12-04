<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin;

use App\Plugins\AbstractPlugin;
use App\Plugins\RegisterServerFeature;
use App\Plugins\RegisterServerFeatureAction;
use App\Plugins\RegisterServiceType;
use App\Plugins\RegisterViews;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions\ActivateDkimKey;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions\CheckDns;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions\CreateProviderRecords;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions\DeleteDkimKey;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions\DnsRecords;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions\GenerateDkimKey;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions\LaravelSetup;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions\RotateDkimKey;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions\SendTestMail;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions\Settings;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Services\Postfix;

class Plugin extends AbstractPlugin
{
    public const FEATURE = 'sendmail';

    public const VIEWS = 'sendmail';

    protected string $name = 'Sendmail (Postfix + DKIM)';

    protected string $description = 'Send-only Postfix with OpenDKIM, so Laravel apps can send mail with MAIL_MAILER=sendmail. Includes DNS instructions, a DNS check and test mails.';

    /**
     * Action key => [label, handler]. The forms come from the handlers (not from the
     * registration), because Vito only asks the handler for its form when the
     * registration has none, and the forms depend on the server.
     *
     * @var array<string, array{0: string, 1: class-string}>
     */
    public const ACTIONS = [
        'dns-records' => ['DNS records', DnsRecords::class],
        'check-dns' => ['Check DNS', CheckDns::class],
        'send-test-mail' => ['Send test mail', SendTestMail::class],
        'laravel-setup' => ['Laravel setup', LaravelSetup::class],
        'generate-dkim-key' => ['Generate DKIM key', GenerateDkimKey::class],
        'rotate-dkim-key' => ['Rotate DKIM key', RotateDkimKey::class],
        'activate-dkim-key' => ['Activate DKIM key', ActivateDkimKey::class],
        'delete-dkim-key' => ['Delete DKIM key', DeleteDkimKey::class],
        'create-dns-records' => ['Create DNS records via provider', CreateProviderRecords::class],
        'settings' => ['Settings', Settings::class],
    ];

    /**
     * Only registrations here: no database queries and no remote work.
     */
    public function boot(): void
    {
        RegisterViews::make(self::VIEWS)
            ->path(__DIR__.'/views')
            ->register();

        RegisterServiceType::make(Postfix::id())
            ->type(Postfix::type())
            ->label('Postfix (send-only)')
            ->handler(Postfix::class)
            ->versions(['latest'])
            ->configPaths([
                [
                    'name' => 'main.cf',
                    'path' => '/etc/postfix/main.cf',
                    'sudo' => true,
                ],
                [
                    'name' => 'opendkim.conf',
                    'path' => '/etc/opendkim.conf',
                    'sudo' => true,
                ],
            ])
            ->register();

        RegisterServerFeature::make(self::FEATURE)
            ->label('Mail (Postfix + DKIM)')
            ->description('Send mail from this server with DKIM signing. Install "Postfix (send-only)" on the Services page first.')
            ->register();

        foreach (self::ACTIONS as $action => [$label, $handler]) {
            RegisterServerFeatureAction::make(self::FEATURE, $action)
                ->label($label)
                ->handler($handler)
                ->register();
        }
    }
}
