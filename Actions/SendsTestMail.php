<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions;

use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\MailState;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Rules;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Script;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * @mixin InteractsWithMail
 */
trait SendsTestMail
{
    protected function sendTestMail(Request $request, MailState $state): void
    {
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
            $output = $this->mailServer()->ssh()->exec(
                Script::view('test-mail', [
                    'from' => $input['from'],
                    'to' => $input['to'],
                    'myhostname' => $state->myhostname() ?? 'localhost',
                    'wait' => SendTestMail::WAIT_SECONDS,
                ]),
                'sendmail-test-mail'
            );
        });

        if (! $ok) {
            return;
        }

        $result = SendTestMail::parseOutput($output);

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
}
