<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions\Site;

use App\Models\Server;
use App\SiteFeatures\Action;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions\InteractsWithMail;

/**
 * Base class for the actions of the "Mail" site feature.
 *
 * Postfix and the DKIM keys belong to the server; these actions show and use
 * them for the sender domain of one site. Like the server actions, active()
 * and form() only read the database.
 */
abstract class SiteMailAction extends Action
{
    use InteractsWithMail;

    protected function mailServer(): Server
    {
        return $this->site->server;
    }
}
