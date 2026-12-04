<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

require_once __DIR__.'/../Helpers.php';

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    sendmailBootPlugin();
});

/**
 * @return array<string, array{0: string, 1: array<string, mixed>}>
 */
function sendmailScripts(): array
{
    // Hostile values: validation rejects these, but the scripts must still quote them safely.
    $evil = "x'; touch /tmp/pwned; echo '";

    return [
        'install' => ['sendmail::ssh.install', ['myhostname' => '', 'inetProtocols' => 'ipv4']],
        'configure' => ['sendmail::ssh.configure', ['myhostname' => $evil, 'inetProtocols' => 'all']],
        'uninstall' => ['sendmail::ssh.uninstall', []],
        'dkim-generate' => ['sendmail::ssh.dkim-generate', ['domain' => $evil, 'selector' => 'vito', 'activate' => true]],
        'dkim-generate-pending' => ['sendmail::ssh.dkim-generate', ['domain' => 'example.com', 'selector' => $evil, 'activate' => false]],
        'dkim-activate' => ['sendmail::ssh.dkim-activate', ['domain' => 'example.com', 'selector' => 'vito']],
        'dkim-delete' => ['sendmail::ssh.dkim-delete', ['domain' => 'example.com', 'selector' => 'vito']],
        'dns-lookup' => ['sendmail::ssh.dns-lookup', [
            'queries' => [['TXT', 'example.com'], ['PTR', '192.0.2.10'], ['TXT', $evil]],
            'keyFiles' => [['example.com', 'vito']],
            'port25' => true,
            'ipv4Only' => true,
        ]],
    ];
}

test('scripts render to valid bash', function (string $view, array $data) {
    $script = view($view, $data)->render();

    expect($script)->toContain('set -e')
        ->not->toContain('{{')
        ->not->toContain('{!!')
        ->not->toContain('@include')
        ->not->toContain('@if');

    $file = tempnam(sys_get_temp_dir(), 'sendmail').'.sh';
    File::put($file, $script);

    $result = Process::run(['bash', '-n', $file]);
    File::delete($file);

    expect($result->successful())->toBeTrue($result->errorOutput());
})->with(sendmailScripts());

test('hostile values only appear single-quoted', function () {
    $script = view('sendmail::ssh.dkim-generate', ['domain' => "x'; touch /tmp/pwned; echo '", 'selector' => 'vito', 'activate' => true])->render();

    expect($script)->toContain("DOMAIN='x'\\''; touch /tmp/pwned; echo '\\'''");
});
