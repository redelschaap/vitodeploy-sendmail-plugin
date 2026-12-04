<?php

/*
 * Shared helpers for the plugin tests. The tests run inside a Vito 4.x checkout,
 * see the "Development" section of the README.
 */

use App\Enums\ServiceStatus;
use App\Models\Server;
use App\Models\Service;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Plugin;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Services\Postfix;
use Illuminate\Support\Facades\View;

if (! function_exists('sendmailBootPlugin')) {
    /**
     * Register the plugin like Vito does for an enabled plugin. Vito loads the
     * registered view paths after booting all plugins, so do that here too.
     */
    function sendmailBootPlugin(): void
    {
        (new Plugin)->boot();
        View::addNamespace(Plugin::VIEWS, dirname(__DIR__).'/views');
    }

    /**
     * @param  array<string, mixed>  $typeData
     */
    function sendmailInstallPostfix(Server $server, array $typeData = []): Service
    {
        /** @var Service $service */
        $service = $server->services()->create([
            'type' => Postfix::type(),
            'name' => Postfix::id(),
            'version' => 'latest',
            'status' => ServiceStatus::READY,
            'type_data' => array_merge([
                'myhostname' => 'mail.example.com',
                'inet_protocols' => 'ipv4',
                'domains' => [],
            ], $typeData),
        ]);

        return $service;
    }

    /**
     * Output of opendkim-genkey's <selector>.txt file.
     */
    function sendmailKeyFile(string $selector = 'vito-web-1', string $domain = 'example.com', ?string $key = null): string
    {
        $key ??= sendmailPublicKey();
        $parts = str_split($key, 250);

        $quoted = implode("\n\t  ", array_map(fn ($p) => '"'.$p.'"', $parts));

        return "$selector._domainkey\tIN\tTXT\t( \"v=DKIM1; h=sha256; k=rsa; \"\n\t  \"p=\"\n\t  $quoted )  ; ----- DKIM key $selector for $domain";
    }

    function sendmailPublicKey(string $seed = 'a'): string
    {
        return 'MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEA'.str_repeat($seed === 'a' ? 'q1Z' : 'x9Y', 110).'IDAQAB';
    }

    /**
     * @param  array<string, array<int, string>>  $answers  "TYPE name" => lines of `dig +short` output
     * @param  array<string, string|null>  $keyFiles  "domain selector" => contents
     */
    function sendmailDnsOutput(array $answers, array $keyFiles = [], ?int $port25 = 0): string
    {
        $out = [];
        foreach ($answers as $query => $lines) {
            $out[] = "::VITO-SENDMAIL Q $query";
            array_push($out, ...$lines);
            $out[] = '::VITO-SENDMAIL RC 0';
        }
        foreach ($keyFiles as $id => $contents) {
            $out[] = "::VITO-SENDMAIL KEYFILE $id";
            if ($contents !== null) {
                $out[] = $contents;
            }
            $out[] = '::VITO-SENDMAIL RC '.($contents === null ? 1 : 0);
        }
        if ($port25 !== null) {
            $out[] = '::VITO-SENDMAIL PORT25';
            $out[] = $port25 === 0
                ? 'Connection to gmail-smtp-in.l.google.com (142.250.0.26) 25 port [tcp/smtp] succeeded!'
                : 'nc: connect to gmail-smtp-in.l.google.com (142.250.0.26) port 25 (tcp) timed out: Operation now in progress';
            $out[] = "::VITO-SENDMAIL RC $port25";
        }
        $out[] = '::VITO-SENDMAIL END';

        return implode("\n", $out)."\n";
    }
}
