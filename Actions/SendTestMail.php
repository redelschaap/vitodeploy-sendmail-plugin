<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions;

use App\DTOs\DynamicField;
use App\DTOs\DynamicForm;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\MailState;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Rules;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Script;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class SendTestMail extends MailAction
{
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

        $fields = [
            DynamicField::make('test_info')
                ->alert()
                ->description('Sends a mail with the sendmail command, the same way Laravel does with MAIL_MAILER=sendmail. Send it to a Gmail address or to the address shown on mail-tester.com, then open the original message/headers and look for dkim=pass, spf=pass and dmarc=pass.')
                ->link(' Open mail-tester.com', 'https://www.mail-tester.com'),
        ];

        if ($domains === []) {
            $fields[] = DynamicField::make('test_no_domains')
                ->alert()
                ->options(['type' => 'warning'])
                ->description('There is no domain with an active DKIM key yet. Generate a DKIM key first; the sender address must use that domain.');
        }

        $fields[] = DynamicField::make('to')
            ->text()
            ->label('Send to')
            ->placeholder('you@gmail.com');

        $fields[] = DynamicField::make('from')
            ->text()
            ->label('From')
            ->default($domains !== [] ? 'test@'.$domains[0] : '')
            ->description('Must use a domain with an active DKIM key on this server: '.($domains === [] ? 'none yet' : implode(', ', $domains)).'.');

        $last = $state?->lastTestMail();
        if ($last !== null) {
            $field = DynamicField::make('test_last')
                ->guide([[
                    'title' => 'Mail log',
                    'description' => "Sent from {$last['from']} to {$last['to']} at {$last['sent_at']}.",
                    'code' => (string) ($last['log'] ?? '') !== '' ? (string) $last['log'] : '(no log lines found)',
                ]])
                ->label('Last test mail')
                ->description('Last test mail: '.$last['summary']);
            $fields[] = $field;
        }

        return DynamicForm::make($fields);
    }

    public function handle(Request $request): void
    {
        $state = $this->state();

        $input = [
            'to' => trim((string) $request->input('to')),
            'from' => trim((string) $request->input('from')),
        ];

        Validator::make($input, [
            'to' => Rules::email(),
            'from' => [
                ...Rules::email(),
                function (string $attribute, mixed $value, Closure $fail) use ($state): void {
                    if (Rules::isEmail((string) $value) && ! in_array(Rules::domainOf((string) $value), $state->signingDomains(), true)) {
                        $fail('The sender domain has no active DKIM key on this server. Use one of: '.(implode(', ', $state->signingDomains()) ?: 'none (generate a DKIM key first)').'.');
                    }
                },
            ],
        ])->validate();

        $output = '';
        $ok = $this->remote($request, function () use (&$output, $state, $input): void {
            $output = $this->server->ssh()->exec(
                Script::view('test-mail', [
                    'from' => $input['from'],
                    'to' => $input['to'],
                    'myhostname' => $state->myhostname() ?? 'localhost',
                    'wait' => self::WAIT_SECONDS,
                ]),
                'sendmail-test-mail'
            );
        });

        if (! $ok) {
            return;
        }

        $result = self::parseOutput($output);

        $state->setLastTestMail([
            'sent_at' => now()->toIso8601String(),
            'from' => $input['from'],
            'to' => $input['to'],
            ...$result,
        ]);

        $type = match ($result['status']) {
            'sent' => 'success',
            'deferred', 'unknown' => 'warning',
            default => 'error',
        };

        $request->session()->flash($type, 'Test mail: '.$result['summary']);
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
