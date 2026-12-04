<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions;

use App\DTOs\DynamicForm;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Forms;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\MailState;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Script;
use Illuminate\Http\Request;

class SendTestMail extends MailAction
{
    use SendsTestMail;

    /** Seconds the script waits for a delivery status in the mail log. */
    public const WAIT_SECONDS = 20;

    public function name(): string
    {
        return 'Send test mail';
    }

    public function form(): ?DynamicForm
    {
        $state = MailState::for($this->server);
        $domains = $state?->signingDomains() ?? [];

        return DynamicForm::make(Forms::testMail($state, $domains !== [] ? 'test@'.$domains[0] : ''));
    }

    public function handle(Request $request): void
    {
        $this->sendTestMail($request, $this->state());
    }

    /**
     * @return array{status: string, queue_id: ?string, summary: string, log: string}
     */
    public static function parseOutput(string $output): array
    {
        $queueId = preg_match('/^::VITO-SENDMAIL QUEUE-ID ([0-9A-Za-z]+)\s*$/m', $output, $m) === 1 ? $m[1] : null;
        $log = preg_match('/^::VITO-SENDMAIL LOG\s*$(.*?)^::VITO-SENDMAIL END/ms', $output, $m) === 1 ? trim($m[1]) : '';

        $status = 'unknown';
        $detail = '';
        // The last status line wins: a deferred mail can be sent on a later attempt.
        if (preg_match_all('/status=(sent|deferred|bounced|expired)\s*(\(.*\))?/', $log, $matches, PREG_SET_ORDER) > 0) {
            $last = end($matches);
            $status = $last[1];
            $detail = isset($last[2]) ? trim($last[2], '() ') : '';
        }

        $summary = match ($status) {
            'sent' => 'delivered to the receiving mail server',
            'deferred' => 'delivery was deferred; Postfix will retry',
            'bounced', 'expired' => 'the receiving mail server rejected the mail',
            default => $queueId === null
                ? 'the mail was handed to sendmail, but it did not show up in the mail log'
                : "queued as $queueId, but no delivery status yet; check the mail log",
        };

        if ($detail !== '') {
            $summary .= " ($detail)";
        }

        return ['status' => $status, 'queue_id' => $queueId, 'summary' => $summary, 'log' => $log];
    }
}
