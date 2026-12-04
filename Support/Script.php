<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support;

use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Plugin;
use Illuminate\Contracts\View\View;

/**
 * Renders the shell scripts in views/ssh. Every value that ends up in a script
 * is passed through escapeshellarg() inside the template.
 */
final class Script
{
    /**
     * @param  array<string, mixed>  $data
     */
    public static function view(string $name, array $data = []): View
    {
        return view(Plugin::VIEWS.'::ssh.'.$name, $data);
    }
}
