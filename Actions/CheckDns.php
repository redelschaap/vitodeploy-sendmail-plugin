<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions;

use App\DTOs\DynamicField;
use App\DTOs\DynamicForm;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Dns\DnsCheck;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\MailState;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Shows the results of the last DNS check; submitting runs a new one.
 */
class CheckDns extends MailAction
{
    use RunsDnsCheck;

    public function name(): string
    {
        return 'Check DNS';
    }

    public function form(): ?DynamicForm
    {
        $state = MailState::for($this->server);
        $check = $state?->dnsCheck();

        $fields = [
            DynamicField::make('check_info')
                ->alert()
                ->description('Checks DKIM, SPF and DMARC per domain, the hostname, reverse DNS and outgoing port 25. The lookups run on this server against the public resolver 1.1.1.1, so caches on the Vito host play no role. DNS changes can take a while to propagate.'),
        ];

        if ($check === null) {
            $fields[] = DynamicField::make('check_none')
                ->alert()
                ->description('No DNS check has run yet. Click "Check DNS" below.');

            return DynamicForm::make($fields);
        }

        $fields[] = DynamicField::make('check_time')
            ->alert()
            ->label('Last check')
            ->description(Carbon::parse($check['checked_at'])->diffForHumans().' ('.$check['checked_at'].'). Click "Check DNS" to run it again.');

        foreach ($check['results'] ?? [] as $i => $result) {
            $status = match ($result['status']) {
                DnsCheck::OK => 'OK',
                DnsCheck::WARNING => 'Warning',
                default => 'Error',
            };

            $field = DynamicField::make('check_result_'.$i)
                ->alert()
                ->label(trim(($result['domain'] ?? 'Server').' · '.$result['label'].' · '.$status))
                ->description($result['message'].(! empty($result['record']) && $result['status'] !== DnsCheck::OK ? ' Suggested record: '.$result['record'] : ''));

            if ($result['status'] !== DnsCheck::OK) {
                $field->options(['type' => 'warning']);
            }

            $fields[] = $field;
        }

        return DynamicForm::make($fields);
    }

    public function handle(Request $request): void
    {
        $this->runDnsCheck($request, $this->state());
    }
}
