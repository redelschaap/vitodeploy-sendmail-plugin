<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions;

use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Dns\DnsCheck;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Dns\DnsChecker;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\MailState;
use Illuminate\Http\Request;

/**
 * @mixin MailAction
 */
trait RunsDnsCheck
{
    protected function runDnsCheck(Request $request, MailState $state): void
    {
        $report = null;

        $ok = $this->remote($request, function () use (&$report, $state): void {
            $report = (new DnsChecker($state))->run();
        });

        if (! $ok || $report === null) {
            return;
        }

        $state->setDnsCheck($report);

        $counts = array_count_values(array_column($report['results'], 'status'));
        $errors = $counts[DnsCheck::ERROR] ?? 0;
        $warnings = $counts[DnsCheck::WARNING] ?? 0;
        $okCount = $counts[DnsCheck::OK] ?? 0;

        $summary = "DNS check finished: $okCount OK, $warnings warning(s), $errors error(s). Open \"Check DNS\" again for the details.";

        $request->session()->flash($errors > 0 ? 'error' : ($warnings > 0 ? 'warning' : 'success'), $summary);
    }
}
