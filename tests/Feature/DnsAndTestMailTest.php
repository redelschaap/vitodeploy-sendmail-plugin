<?php

use App\Facades\SSH;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\MailState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

require_once __DIR__.'/../Helpers.php';

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    sendmailBootPlugin();
    $this->server->update(['name' => 'Web 1', 'ip' => '192.0.2.10']);
    $this->service = sendmailInstallPostfix($this->server);
    (new MailState($this->service))->addKey('example.com', 'vito-web-1', 'v=DKIM1; h=sha256; k=rsa; p='.sendmailPublicKey(), MailState::KEY_ACTIVE);
});

function sendmailFeatureAction(string $action): string
{
    return route('server-features.action', [test()->server, 'sendmail', $action]);
}

/**
 * @return array<int, array<string, mixed>>
 */
function sendmailForm(string $action): array
{
    return test()->server->fresh()->features()['sendmail']['actions'][$action]['form'];
}

test('the DNS records guide shows copy-ready records before any check', function () {
    $form = collect(sendmailForm('dns-records'));
    $steps = collect($form->firstWhere('name', 'records_domain_0')['componentProps']['steps']);

    $codes = $steps->pluck('code')->all();
    $value = 'v=DKIM1; h=sha256; k=rsa; p='.sendmailPublicKey();

    expect($codes)->toContain('vito-web-1._domainkey.example.com')
        ->and($codes)->toContain($value)
        ->and($codes)->toContain('v=spf1 ip4:192.0.2.10 ~all')
        ->and($codes)->toContain('v=DMARC1; p=none; rua=mailto:dmarc-reports@example.com');

    // Split version: every string at most 255 characters.
    $split = $steps->first(fn ($s) => str_contains($s['title'], 'split'))['code'];
    preg_match_all('/"([^"]*)"/', $split, $m);
    expect(max(array_map('strlen', $m[1])))->toBeLessThanOrEqual(255)
        ->and(implode('', $m[1]))->toBe($value);

    $spf = $steps->first(fn ($s) => str_starts_with($s['title'], 'SPF'));
    expect($spf['description'])->toContain('only one SPF record');

    $server = collect($form->firstWhere('name', 'records_server')['componentProps']['steps']);
    expect($server->pluck('code')->implode("\n"))->toContain('192.0.2.10  →  mail.example.com')
        ->and($server->firstWhere('title', 'Reverse DNS (PTR)')['description'])->toContain('hosting provider');
});

test('the DNS check stores results and the guide proposes a merged SPF record', function () {
    SSH::fake(sendmailDnsOutput([
        'TXT vito-web-1._domainkey.example.com' => ['"v=DKIM1; h=sha256; k=rsa; p='.sendmailPublicKey().'"'],
        'TXT example.com' => ['"v=spf1 include:_spf.google.com ~all"'],
        'TXT _spf.google.com' => ['"v=spf1 ip4:35.190.247.0/24 ~all"'],
        'TXT _dmarc.example.com' => ['"v=DMARC1; p=reject; rua=mailto:d@example.com"'],
        'A mail.example.com' => ['192.0.2.10'],
        'PTR 192.0.2.10' => [],
    ], ['example.com vito-web-1' => sendmailKeyFile()], 1));

    $this->actingAs($this->user)
        ->post(sendmailFeatureAction('check-dns'))
        ->assertSessionDoesntHaveErrors()
        ->assertSessionHas('error');

    SSH::assertExecutedContains('RESOLVER="1.1.1.1"');
    SSH::assertExecutedContains("sendmail_query 'TXT' '_dmarc.example.com'");
    SSH::assertExecutedContains('nc -vz  -4  -w 5 gmail-smtp-in.l.google.com 25');

    $check = (new MailState($this->service->fresh()))->dnsCheck();
    $statuses = collect($check['results'])->mapWithKeys(fn ($r) => [$r['check'] => $r['status']])->all();

    expect($statuses)->toMatchArray([
        'dkim' => 'ok',
        'spf' => 'error',
        'dmarc' => 'ok',
        'hostname' => 'ok',
        'ptr' => 'error',
        'port25' => 'error',
    ]);

    // The check result is shown in the form, and the records guide uses the facts.
    $alerts = collect(sendmailForm('check-dns'))->pluck('description')->implode("\n");
    expect($alerts)->toContain('does not authorize this server');

    $steps = collect(collect(sendmailForm('dns-records'))->firstWhere('name', 'records_domain_0')['componentProps']['steps']);
    expect($steps->pluck('code')->all())
        ->toContain('v=spf1 include:_spf.google.com ip4:192.0.2.10 ~all')
        ->toContain('v=DMARC1; p=reject; rua=mailto:d@example.com')
        ->not->toContain('v=DMARC1; p=none; rua=mailto:dmarc-reports@example.com');
});
