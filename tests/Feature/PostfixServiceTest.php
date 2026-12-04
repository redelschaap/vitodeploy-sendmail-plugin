<?php

use App\Enums\ServiceStatus;
use App\Facades\SSH;
use App\Models\Service;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Services\Postfix;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\MailState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

require_once __DIR__.'/../Helpers.php';

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    sendmailBootPlugin();
});

test('registers the service type, feature and actions', function () {
    expect(config('service.services.postfix.type'))->toBe('mail')
        ->and(config('service.services.postfix.handler'))->toBe(Postfix::class)
        ->and(array_column(config('service.services.postfix.config_paths'), 'path'))->toBe(['/etc/postfix/main.cf', '/etc/opendkim.conf'])
        ->and(config('server.features.sendmail.actions'))->toHaveKeys(['generate-dkim-key', 'check-dns-records', 'send-test-mail', 'configure'])
        ->and(config('server.features.sendmail.actions'))->not->toHaveKeys(['dns-records', 'check-dns', 'settings'])
        // Vito shows the label on the menu item, as dialog title and on the submit button.
        ->and(config('server.features.sendmail.actions.configure.label'))->toBe('Configure')
        ->and(config('server.features.sendmail.actions.check-dns-records.label'))->toBe('Check DNS records');
});

test('installs postfix as a send-only MTA with OpenDKIM', function () {
    SSH::fake("Setting up postfix ...\nVITO_SENDMAIL_MYHOSTNAME=web-1.example.com\n");

    $this->actingAs($this->user)
        ->post(route('services.store', $this->server), ['name' => 'postfix', 'version' => 'latest'])
        ->assertSessionDoesntHaveErrors();

    /** @var Service $service */
    $service = $this->server->services()->where('name', 'postfix')->firstOrFail();

    expect($service->status)->toBe(ServiceStatus::READY)
        ->and($service->type)->toBe('mail')
        ->and((new MailState($service))->myhostname())->toBe('web-1.example.com');

    SSH::assertExecutedContains('debconf-set-selections');
    SSH::assertExecutedContains('postfix postfix/main_mailer_type select Internet Site');
    SSH::assertExecutedContains('apt-get install -y postfix opendkim opendkim-tools mailutils');
    SSH::assertExecutedContains('postconf -e "inet_interfaces = loopback-only"');
    SSH::assertExecutedContains('postconf -e "mydestination = localhost"');
    SSH::assertExecutedContains('postconf -e "relayhost ="');
    SSH::assertExecutedContains('postconf -e "smtp_tls_security_level = may"');
    SSH::assertExecutedContains('postconf -e "smtpd_milters = $MILTER"');
    SSH::assertExecutedContains('postconf -e "non_smtpd_milters = $MILTER"');
    SSH::assertExecutedContains('postconf -e "milter_default_action = accept"');
    SSH::assertExecutedContains('sendmail_set_conf /etc/opendkim.conf Socket "inet:8891@127.0.0.1"');
});

test('cannot install postfix twice', function () {
    SSH::fake();
    sendmailInstallPostfix($this->server);

    $this->actingAs($this->user)
        ->post(route('services.store', $this->server), ['name' => 'postfix', 'version' => 'latest'])
        ->assertSessionHasErrors('type');
});

test('uninstall is refused while DKIM keys exist', function () {
    SSH::fake();
    $service = sendmailInstallPostfix($this->server);
    (new MailState($service))->addKey('example.com', 'vito-web-1', 'v=DKIM1; k=rsa; p='.sendmailPublicKey(), MailState::KEY_ACTIVE);

    $this->actingAs($this->user)
        ->delete(route('services.destroy', [$this->server, $service]))
        ->assertSessionHasErrors('service');

    expect($service->fresh()->status)->toBe(ServiceStatus::READY);
    SSH::assertNotExecutedContains('apt-get purge');
});

test('uninstall removes packages and configuration when no keys are left', function () {
    SSH::fake();
    $service = sendmailInstallPostfix($this->server);

    $this->actingAs($this->user)
        ->delete(route('services.destroy', [$this->server, $service]))
        ->assertSessionDoesntHaveErrors();

    expect(Service::query()->find($service->id))->toBeNull();
    SSH::assertExecutedContains('apt-get purge -y postfix opendkim opendkim-tools mailutils');
    SSH::assertExecutedContains('rm -rf /etc/opendkim /etc/opendkim.conf /etc/postfix');
});

test('mail actions are inactive until postfix is ready', function () {
    $features = $this->server->features();
    expect($features['sendmail']['actions']['generate-dkim-key']['active'])->toBeFalse();

    sendmailInstallPostfix($this->server);
    $features = $this->server->fresh()->features();
    expect($features['sendmail']['actions']['generate-dkim-key']['active'])->toBeTrue()
        ->and($features['sendmail']['actions']['rotate-dkim-key']['active'])->toBeFalse();
});

test('configure validates the hostname and applies it with postconf', function () {
    SSH::fake("VITO_SENDMAIL_MYHOSTNAME=mail.example.org\n");
    $service = sendmailInstallPostfix($this->server);

    $this->actingAs($this->user)
        ->post(route('server-features.action', [$this->server, 'sendmail', 'configure']), ['myhostname' => 'not a host; reboot', 'inet_protocols' => 'ipv4'])
        ->assertSessionHasErrors('myhostname');

    $this->actingAs($this->user)
        ->post(route('server-features.action', [$this->server, 'sendmail', 'configure']), ['myhostname' => 'Mail.Example.org', 'inet_protocols' => 'all'])
        ->assertSessionDoesntHaveErrors()
        ->assertSessionHas('success');

    $state = new MailState($service->fresh());
    expect($state->myhostname())->toBe('mail.example.org')
        ->and($state->inetProtocols())->toBe('all');

    SSH::assertExecutedContains("MYHOSTNAME='mail.example.org'");
    SSH::assertExecutedContains("INET_PROTOCOLS='all'");
});
