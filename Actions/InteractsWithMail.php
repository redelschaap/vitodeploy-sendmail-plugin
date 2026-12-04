<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions;

use App\Exceptions\SSHError;
use App\Models\Server;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Dkim;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\MailState;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Shared by the server feature actions and the site feature actions.
 */
trait InteractsWithMail
{
    /**
     * The server that runs Postfix: the server itself, or the server of the site.
     */
    abstract protected function mailServer(): Server;

    public function active(): bool
    {
        return MailState::isReady($this->mailServer());
    }

    protected function state(): MailState
    {
        $state = MailState::for($this->mailServer());

        if ($state === null) {
            throw ValidationException::withMessages([
                'service' => 'Postfix is not installed on this server. Install it on the Services page first.',
            ]);
        }

        return $state;
    }

    /**
     * Run remote work and turn SSH failures into an error toast instead of a server error.
     */
    protected function remote(Request $request, callable $callback): bool
    {
        try {
            $callback();

            return true;
        } catch (SSHError $e) {
            $request->session()->flash('error', 'The command on the server failed: '.str($e->getMessage())->limit(300));

            return false;
        }
    }

    /**
     * Key select options are DKIM record names: "<selector>._domainkey.<domain>".
     *
     * @return array{0: string, 1: string} [domain, selector]
     */
    protected function parseKeyOption(MailState $state, string $option): array
    {
        foreach ($state->domains() as $domain => $keys) {
            foreach ($keys as $key) {
                if (Dkim::recordName($key['selector'], $domain) === $option) {
                    return [$domain, $key['selector']];
                }
            }
        }

        throw new RuntimeException("Unknown DKIM key $option");
    }
}
