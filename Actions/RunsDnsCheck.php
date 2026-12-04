<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions;

use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Dns\DnsCheck;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Dns\DnsChecker;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\MailState;
use Illuminate\Http\Request;

/**
 * @mixin InteractsWithMail
 */
trait RunsDnsCheck
{
    /**
     * Run the DNS check for all domains, or only for $domain. A check for one
     * domain is merged into the stored results of the other domains.
     */
    protected function runDnsCheck(Request $request, MailState $state, ?string $domain = null): void
    {
        $report = null;
        $domains = $domain === null ? null : [$domain => $state->keys($domain)];

        $ok = $this->remote($request, function () use (&$report, $state, $domains): void {
            $report = (new DnsChecker($state))->run($domains);
        });

        if (! $ok || $report === null) {
            return;
        }

        if ($domain === null) {
            $state->setDnsCheck($report);
        } else {
            $state->mergeDnsCheck($report, [$domain]);
        }

        $counts = array_count_values(array_column($report['results'], 'status'));
        $errors = $counts[DnsCheck::ERROR] ?? 0;
        $warnings = $counts[DnsCheck::WARNING] ?? 0;
        $okCount = $counts[DnsCheck::OK] ?? 0;

        $summary = "DNS check finished: $okCount OK, $warnings warning(s), $errors error(s). Open \"Check DNS records\" again for the details.";

        $request->session()->flash($errors > 0 ? 'error' : ($warnings > 0 ? 'warning' : 'success'), $summary);
    }
}
