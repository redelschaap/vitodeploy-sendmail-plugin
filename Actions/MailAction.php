<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions;

use App\Models\Server;
use App\ServerFeatures\Action;

/**
 * Base class for the actions of the "Mail (Postfix + DKIM)" server feature.
 *
 * Server features are shown for every server, so each action is only active
 * when Postfix is installed and ready. active() and form() run on every load
 * of the Features page and therefore only read the database, never SSH.
 */
abstract class MailAction extends Action
{
    use InteractsWithMail;

    protected function mailServer(): Server
    {
        return $this->server;
    }
}
