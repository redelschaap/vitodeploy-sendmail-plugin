<?php

use App\Facades\SSH;
use App\Models\Site;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\MailState;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\SiteMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

require_once __DIR__.'/../Helpers.php';

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    sendmailBootPlugin();
    $this->server->update(['name' => 'Web 1', 'ip' => '192.0.2.10']);
    $this->site->update(['domain' => 'www.example.com']);
});

function sendmailSiteAction(string $action, ?Site $site = null): string
{
    $site ??= test()->site;

    return route('site-features.action', [$site->server, $site, 'sendmail', $action]);
}

/**
 * @return array<int, array<string, mixed>>
 */
function sendmailSiteForm(string $action): array
{
    return test()->site->fresh()->features()['sendmail']['actions'][$action]['form'];
}

function sendmailEnv(): string
{
    return implode("\n", [
        'APP_NAME=Vito',
        'APP_KEY=base64:secret=',
        '# mail settings',
        'MAIL_MAILER=smtp',
        'MAIL_HOST=127.0.0.1',
    ]);
}

test('the site feature is registered for app site types only', function () {
    expect(config('site.types.laravel.features.sendmail.actions'))->toHaveKeys(['set-up-mail', 'check-dns-records', 'send-test-mail'])
        ->and(config('site.types.php.features.sendmail'))->not->toBeNull()
        ->and(config('site.types.wordpress.features.sendmail'))->not->toBeNull()
        ->and(config('site.types.load-balancer.features.sendmail'))->toBeNull()
        ->and(config('server.features.sendmail.actions'))->not->toHaveKey('laravel-setup');
});

test('site actions are inactive until postfix is installed on the server', function () {
    expect($this->site->features()['sendmail']['actions']['set-up-mail']['active'])->toBeFalse();

    sendmailInstallPostfix($this->server);

    expect($this->site->fresh()->features()['sendmail']['actions']['set-up-mail']['active'])->toBeTrue();
});

test('the sender defaults to the site domain, or a parent domain that already signs', function () {
    $service = sendmailInstallPostfix($this->server);
    $form = collect(sendmailSiteForm('set-up-mail'));
    expect($form->firstWhere('name', 'from')['default'])->toBe('hello@example.com');

    $this->site->update(['domain' => 'app.shop.example.org']);
    (new MailState($service))->addKey('example.org', 'vito-web-1', 'v=DKIM1; k=rsa; p='.sendmailPublicKey(), MailState::KEY_ACTIVE);

    $form = collect(sendmailSiteForm('set-up-mail'));
    expect($form->firstWhere('name', 'from')['default'])->toBe('hello@example.org')
        ->and($form->firstWhere('name', 'generate_key')['default'])->toBeFalse();
});

test('shows the .env lines to copy for a Laravel site', function () {
    sendmailInstallPostfix($this->server);

    $guide = collect(sendmailSiteForm('set-up-mail'))->firstWhere('name', 'instructions');

    expect($guide['componentProps']['steps'][0]['code'])
        ->toContain('MAIL_MAILER=sendmail')
        ->toContain('MAIL_SENDMAIL_PATH="/usr/sbin/sendmail -bs -i"')
        ->toContain('MAIL_FROM_ADDRESS="hello@example.com"')
        ->and(collect(sendmailSiteForm('set-up-mail'))->pluck('name'))->toContain('update_env');
});

test('non-Laravel sites get instructions and no .env option', function () {
    sendmailInstallPostfix($this->server);
    $this->site->update(['type' => 'wordpress']);

    $form = collect(sendmailSiteForm('set-up-mail'));

    expect($form->firstWhere('name', 'instructions')['componentProps']['steps'][0]['code'])->toContain("wp_mail_from', fn () => 'hello@example.com'")
        ->and($form->pluck('name'))->not->toContain('update_env');
});

test('set up mail generates a key for the sender domain and stores the sender', function () {
    $service = sendmailInstallPostfix($this->server);
    SSH::fake("::VITO-SENDMAIL-KEY-BEGIN\n".sendmailKeyFile('vito-web-1')."\n::VITO-SENDMAIL-KEY-END\n");

    $this->actingAs($this->user)
        ->post(sendmailSiteAction('set-up-mail'), ['from' => 'noreply@example.com', 'generate_key' => true, 'selector' => 'vito-web-1'])
        ->assertSessionDoesntHaveErrors()
        ->assertSessionHas('success');

    SSH::assertExecutedContains("DOMAIN='example.com'");
    SSH::assertNotExecutedContains('config:cache');

    expect((new MailState($service->fresh()))->activeKey('example.com')['selector'])->toBe('vito-web-1')
        ->and(SiteMail::storedSender($this->site->fresh()))->toBe('noreply@example.com');
});

test('set up mail refuses a domain without key when generating is off', function () {
    sendmailInstallPostfix($this->server);
    SSH::fake();

    $this->actingAs($this->user)
        ->post(sendmailSiteAction('set-up-mail'), ['from' => 'hello@example.com', 'generate_key' => false])
        ->assertSessionHasErrors('generate_key');

    $this->actingAs($this->user)
        ->post(sendmailSiteAction('set-up-mail'), ['from' => "hello@example.com\nBcc: x@evil.test", 'generate_key' => true])
        ->assertSessionHasErrors('from');

    expect(SSH::getExecutedCommands())->toBe([])
        ->and(SiteMail::storedSender($this->site->fresh()))->toBeNull();
});

test('set up mail does not skip a pending key', function () {
    $service = sendmailInstallPostfix($this->server);
    (new MailState($service))->addKey('example.com', 'vito-new', 'v=DKIM1; k=rsa; p='.sendmailPublicKey(), MailState::KEY_PENDING);
    SSH::fake();

    $this->actingAs($this->user)
        ->post(sendmailSiteAction('set-up-mail'), ['from' => 'hello@example.com', 'generate_key' => true, 'selector' => 'vito-web-1'])
        ->assertSessionHasErrors('from');
});

test('set up mail can update the .env of a Laravel site, keeping the other lines', function () {
    $service = sendmailInstallPostfix($this->server);
    (new MailState($service))->addKey('example.com', 'vito-web-1', 'v=DKIM1; k=rsa; p='.sendmailPublicKey(), MailState::KEY_ACTIVE);
    // The fake returns the same output for every command: here it serves as the current .env.
    SSH::fake(sendmailEnv());

    $this->actingAs($this->user)
        ->post(sendmailSiteAction('set-up-mail'), ['from' => 'hello@example.com', 'update_env' => true, 'cache_config' => true])
        ->assertSessionDoesntHaveErrors()
        ->assertSessionHas('success');

    // Vito uploads to /tmp first and then moves the file into place.
    SSH::assertExecutedContains('/home/vito/vito.test/.env');
    expect(SSH::getUploadedContent())->toBe(implode("\n", [
        'APP_NAME=Vito',
        'APP_KEY=base64:secret=',
        '# mail settings',
        'MAIL_MAILER=sendmail',
        'MAIL_HOST=127.0.0.1',
        '',
        'MAIL_SENDMAIL_PATH="/usr/sbin/sendmail -bs -i"',
        'MAIL_FROM_ADDRESS=hello@example.com',
    ]));

    SSH::assertExecutedContains('"$PHP_BIN" artisan config:cache');
    SSH::assertExecutedContains("APP_PATH='/home/vito/vito.test'");
});

test('set up mail never writes a .env it could not read', function () {
    $service = sendmailInstallPostfix($this->server);
    (new MailState($service))->addKey('example.com', 'vito-web-1', 'v=DKIM1; k=rsa; p='.sendmailPublicKey(), MailState::KEY_ACTIVE);
    SSH::fake('');

    $this->actingAs($this->user)
        ->post(sendmailSiteAction('set-up-mail'), ['from' => 'hello@example.com', 'update_env' => true])
        ->assertSessionHasErrors('update_env');

    expect(SSH::getUploadedContent())->toBe('');
});

test('site DNS records and check are limited to the sender domain', function () {
    $service = sendmailInstallPostfix($this->server);
    $state = new MailState($service);
    $state->addKey('example.com', 'vito-web-1', 'v=DKIM1; h=sha256; k=rsa; p='.sendmailPublicKey(), MailState::KEY_ACTIVE);
    $state->addKey('other.test', 'vito-web-1', 'v=DKIM1; k=rsa; p='.sendmailPublicKey('b'), MailState::KEY_ACTIVE);
    $state->setDnsCheck([
        'checked_at' => now()->subDay()->toIso8601String(),
        'results' => [
            ['domain' => 'other.test', 'check' => 'spf', 'label' => 'SPF', 'status' => 'error', 'message' => 'old other.test result', 'record' => null],
            ['domain' => 'example.com', 'check' => 'spf', 'label' => 'SPF', 'status' => 'error', 'message' => 'stale example.com result', 'record' => null],
        ],
        'facts' => ['spf' => ['other.test' => ['records' => [], 'proposal' => 'x', 'ok' => false]], 'dmarc' => []],
    ]);
    SiteMail::storeSender($this->site, 'hello@example.com');

    $records = collect(sendmailSiteForm('check-dns-records'));
    expect($records->pluck('name')->all())->toContain('records_domain_0')
        ->and($records->firstWhere('name', 'records_domain_0')['label'])->toBe('DNS records for example.com');

    SSH::fake(sendmailDnsOutput([
        'TXT vito-web-1._domainkey.example.com' => ['"v=DKIM1; h=sha256; k=rsa; p='.sendmailPublicKey().'"'],
        'TXT example.com' => ['"v=spf1 ip4:192.0.2.10 ~all"'],
        'TXT _dmarc.example.com' => ['"v=DMARC1; p=none; rua=mailto:d@example.com"'],
        'A mail.example.com' => ['192.0.2.10'],
        'PTR 192.0.2.10' => ['mail.example.com.'],
    ], ['example.com vito-web-1' => sendmailKeyFile()]));

    $this->actingAs($this->user)
        ->post(sendmailSiteAction('check-dns-records'))
        ->assertSessionDoesntHaveErrors()
        ->assertSessionHas('success');

    SSH::assertNotExecutedContains('other.test');

    $check = (new MailState($service->fresh()))->dnsCheck();
    $messages = collect($check['results'])->pluck('message')->implode("\n");

    expect($messages)->toContain('old other.test result')
        ->not->toContain('stale example.com result')
        ->and($check['facts']['spf'])->toHaveKeys(['other.test', 'example.com']);

    $alerts = collect(sendmailSiteForm('check-dns-records'))->pluck('label')->implode("\n");
    expect($alerts)->toContain('example.com · SPF · OK')
        ->not->toContain('other.test');
});

test('the site test mail uses the sender of the site', function () {
    $service = sendmailInstallPostfix($this->server);
    (new MailState($service))->addKey('example.com', 'vito-web-1', 'v=DKIM1; k=rsa; p='.sendmailPublicKey(), MailState::KEY_ACTIVE);
    SiteMail::storeSender($this->site, 'noreply@example.com');

    expect(collect(sendmailSiteForm('send-test-mail'))->firstWhere('name', 'from')['default'])->toBe('noreply@example.com');

    SSH::fake("::VITO-SENDMAIL QUEUE-ID 4AbC12\n::VITO-SENDMAIL LOG\nx postfix/smtp[1]: 4AbC12: status=sent (250 OK)\n::VITO-SENDMAIL END");

    $this->actingAs($this->user)
        ->post(sendmailSiteAction('send-test-mail'), ['to' => 'you@gmail.com', 'from' => 'noreply@example.com'])
        ->assertSessionDoesntHaveErrors()
        ->assertSessionHas('success');
});
