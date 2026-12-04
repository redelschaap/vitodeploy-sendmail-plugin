<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions;

use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Dkim;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\MailState;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Script;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * @mixin InteractsWithMail
 */
trait GeneratesDkimKeys
{
    /**
     * Generate the key on the server and store its public part.
     */
    protected function generateKey(Request $request, MailState $state, string $domain, string $selector, bool $activate): bool
    {
        $output = '';

        $ok = $this->remote($request, function () use (&$output, $domain, $selector, $activate): void {
            $output = $this->mailServer()->ssh()->exec(
                Script::view('dkim-generate', [
                    'domain' => $domain,
                    'selector' => $selector,
                    'activate' => $activate,
                ]),
                'sendmail-dkim-generate'
            );
        });

        if (! $ok) {
            return false;
        }

        $record = self::extractRecord($output);

        if ($record === null) {
            throw ValidationException::withMessages([
                'domain' => 'The key was generated, but its public key could not be read from the server. Check the server logs for "sendmail-dkim-generate".',
            ]);
        }

        $state->addKey($domain, $selector, $record, $activate ? MailState::KEY_ACTIVE : MailState::KEY_PENDING);

        return true;
    }

    public static function extractRecord(string $output): ?string
    {
        if (preg_match('/::VITO-SENDMAIL-KEY-BEGIN\s*(.*?)\s*::VITO-SENDMAIL-KEY-END/s', $output, $m) !== 1) {
            return null;
        }

        return Dkim::parseKeyFile($m[1]);
    }
}
