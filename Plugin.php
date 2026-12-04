<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin;

use App\Plugins\AbstractPlugin;
use App\Plugins\RegisterViews;

class Plugin extends AbstractPlugin
{
    public const VIEWS = 'sendmail';

    protected string $name = 'Sendmail (Postfix + DKIM)';

    protected string $description = 'Send-only Postfix with OpenDKIM, so Laravel apps can send mail with MAIL_MAILER=sendmail. Includes DNS instructions, a DNS check and test mails.';

    /**
     * Only registrations here: no database queries and no remote work.
     */
    public function boot(): void
    {
        RegisterViews::make(self::VIEWS)
            ->path(__DIR__.'/views')
            ->register();
    }
}
