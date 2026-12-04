<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Services;

use App\DTOs\ServiceLog;
use App\Exceptions\SSHError;
use App\Services\AbstractService;
use App\Services\HasLogs;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\MailState;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Rules;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Script;
use Closure;
use Illuminate\Validation\Rule;

/**
 * Postfix as a send-only MTA with OpenDKIM signing.
 *
 * Mail is delivered directly to the receiving mail servers (port 25);
 * there is deliberately no relayhost option.
 */
class Postfix extends AbstractService implements HasLogs
{
    public static function id(): string
    {
        return 'postfix';
    }

    public static function type(): string
    {
        return 'mail';
    }

    public function unit(): string
    {
        return 'postfix';
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function creationRules(array $input): array
    {
        return [
            'type' => [
                function (string $attribute, mixed $value, Closure $fail): void {
                    $exists = $this->service->server->services()
                        ->where(fn ($query) => $query->where('name', self::id())->orWhere('type', self::type()))
                        ->exists();

                    if ($exists) {
                        $fail('A mail server (Postfix) is already installed on this server.');
                    }
                },
            ],
            'version' => [
                'required',
                Rule::in(['latest']),
            ],
        ];
    }

    /**
     * The install dialog of Vito only sends name and version, so the hostname is
     * detected on the server during installation and can be changed afterwards.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function creationData(array $input): array
    {
        return [
            'myhostname' => null,
            'inet_protocols' => 'ipv4',
            'domains' => [],
        ];
    }

    /**
     * Uninstalling would delete the DKIM keys; require deleting them explicitly first.
     *
     * @return array<string, mixed>
     */
    public function deletionRules(): array
    {
        return [
            'service' => [
                function (string $attribute, mixed $value, Closure $fail): void {
                    if ((new MailState($this->service))->hasKeys()) {
                        $fail('This server still has DKIM keys. Delete them first under Features > Mail (Postfix + DKIM) > Delete DKIM key, then uninstall Postfix.');
                    }
                },
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function data(): array
    {
        $state = new MailState($this->service);

        return [
            'myhostname' => $state->myhostname(),
            'inet_protocols' => $state->inetProtocols(),
            'domains' => array_keys($state->domains()),
        ];
    }

    /**
     * @throws SSHError
     */
    public function install(): void
    {
        $state = new MailState($this->service);

        $output = $this->service->server->ssh()
            ->setLog($this->service->log)
            ->exec(
                Script::view('install', [
                    'myhostname' => $state->myhostname() ?? '',
                    'inetProtocols' => $state->inetProtocols(),
                ]),
                'install-postfix'
            );

        $this->storeDetectedHostname($output);

        event('service.installed', $this->service);
        $this->service->server->os()->cleanup();
    }

    /**
     * Apply the stored settings (myhostname, inet_protocols) to the server.
     *
     * @throws SSHError
     */
    public function configure(): void
    {
        $state = new MailState($this->service);

        $output = $this->service->server->ssh()->exec(
            Script::view('configure', [
                'myhostname' => $state->myhostname() ?? '',
                'inetProtocols' => $state->inetProtocols(),
            ]),
            'configure-postfix'
        );

        $this->storeDetectedHostname($output);
    }

    /**
     * @throws SSHError
     */
    public function uninstall(): void
    {
        $this->service->server->ssh()->exec(
            Script::view('uninstall'),
            'uninstall-postfix'
        );

        event('service.uninstalled', $this->service);
    }

    public function versionCommand(): ?string
    {
        return 'postconf -h mail_version 2>/dev/null | tr -d "\n"';
    }

    /**
     * @return array<int, ServiceLog>
     */
    public function logs(): array
    {
        return [
            new ServiceLog(
                key: 'postfix:mail',
                serviceLabel: 'Postfix',
                label: 'Mail log',
                source: ServiceLog::SOURCE_FILE,
                target: '/var/log/mail.log',
            ),
            new ServiceLog(
                key: 'postfix:journal',
                serviceLabel: 'Postfix',
                label: 'Postfix journal',
                source: ServiceLog::SOURCE_JOURNAL,
                target: 'postfix@-.service',
            ),
            new ServiceLog(
                key: 'postfix:opendkim',
                serviceLabel: 'Postfix',
                label: 'OpenDKIM journal',
                source: ServiceLog::SOURCE_JOURNAL,
                target: 'opendkim.service',
            ),
        ];
    }

    private function storeDetectedHostname(string $output): void
    {
        if (preg_match('/^VITO_SENDMAIL_MYHOSTNAME=(\S+)\s*$/m', $output, $m) !== 1) {
            return;
        }

        $hostname = Rules::normalizeDomain($m[1]);
        $state = new MailState($this->service);

        if ($state->myhostname() !== $hostname) {
            $state->setMyhostname($hostname);
        }
    }
}
