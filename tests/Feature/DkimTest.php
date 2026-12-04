<?php

use App\Facades\SSH;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Dkim;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\MailState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

require_once __DIR__.'/../Helpers.php';

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    sendmailBootPlugin();
    $this->server->update(['name' => 'Web 1', 'ip' => '192.0.2.10']);
    $this->service = sendmailInstallPostfix($this->server);
});

function sendmailAction(string $action): string
{
    return route('server-features.action', [test()->server, 'sendmail', $action]);
}

function sendmailGenerateOutput(string $selector, string $domain = 'example.com', ?string $key = null): string
{
    return "::VITO-SENDMAIL-KEY-BEGIN\n".sendmailKeyFile($selector, $domain, $key)."\n::VITO-SENDMAIL-KEY-END\n";
}

test('the generate form suggests a selector based on the server name', function () {
    $form = collect($this->server->features()['sendmail']['actions']['generate-dkim-key']['form']);

    expect($form->firstWhere('name', 'selector')['default'])->toBe('vito-web-1');
});

test('generates a DKIM key and stores the public key', function () {
    SSH::fake(sendmailGenerateOutput('vito-web-1'));

    $this->actingAs($this->user)
        ->post(sendmailAction('generate-dkim-key'), ['domain' => 'Example.com', 'selector' => 'vito-web-1'])
        ->assertSessionDoesntHaveErrors()
        ->assertSessionHas('success');

    SSH::assertExecutedContains("DOMAIN='example.com'");
    SSH::assertExecutedContains("SELECTOR='vito-web-1'");
    SSH::assertExecutedContains('opendkim-genkey -b 2048 -h sha256 -d "$DOMAIN" -s "$SELECTOR" -D "$KEY_DIR"');
    SSH::assertExecutedContains('KEY_DIR="/etc/opendkim/keys/$DOMAIN"');
    SSH::assertExecutedContains('| sudo tee -a /etc/opendkim/KeyTable');
    SSH::assertExecutedContains('echo "*@$DOMAIN $KEY_ID" | sudo tee -a /etc/opendkim/SigningTable');

    $state = new MailState($this->service->fresh());
    $key = $state->activeKey('example.com');

    expect($key['selector'])->toBe('vito-web-1')
        ->and($key['public_key'])->toBe(sendmailPublicKey())
        ->and($key['record'])->toStartWith('v=DKIM1; h=sha256; k=rsa; p=');
});

test('supports multiple domains per server and keeps existing keys', function () {
    SSH::fake(sendmailGenerateOutput('vito-web-1'));
    $this->actingAs($this->user)->post(sendmailAction('generate-dkim-key'), ['domain' => 'example.com', 'selector' => 'vito-web-1']);
    $this->actingAs($this->user)->post(sendmailAction('generate-dkim-key'), ['domain' => 'example.org', 'selector' => 'vito-web-1'])
        ->assertSessionDoesntHaveErrors();

    $state = new MailState($this->service->fresh());
    expect(array_keys($state->domains()))->toBe(['example.com', 'example.org'])
        ->and($state->data()['myhostname'])->toBe('mail.example.com');
});

test('rejects unsafe or invalid input', function (array $input, string $field) {
    SSH::fake();

    $this->actingAs($this->user)
        ->post(sendmailAction('generate-dkim-key'), $input)
        ->assertSessionHasErrors($field);

    expect(SSH::getExecutedCommands())->toBe([]);
})->with([
    'shell in domain' => [['domain' => 'example.com; rm -rf /', 'selector' => 'vito'], 'domain'],
    'subshell in domain' => [['domain' => '$(id).example.com', 'selector' => 'vito'], 'domain'],
    'no tld' => [['domain' => 'localhost', 'selector' => 'vito'], 'domain'],
    'quote in selector' => [['domain' => 'example.com', 'selector' => "vito'x"], 'selector'],
    'underscore in selector' => [['domain' => 'example.com', 'selector' => 'vito_web'], 'selector'],
    'empty selector' => [['domain' => 'example.com', 'selector' => ''], 'selector'],
]);

test('a second key for the same domain must be created by rotating', function () {
    (new MailState($this->service))->addKey('example.com', 'vito-web-1', 'v=DKIM1; k=rsa; p='.sendmailPublicKey(), MailState::KEY_ACTIVE);
    SSH::fake();

    $this->actingAs($this->user)
        ->post(sendmailAction('generate-dkim-key'), ['domain' => 'example.com', 'selector' => 'vito-new'])
        ->assertSessionHasErrors('domain');
});

test('rotating creates a pending key that does not sign yet', function () {
    (new MailState($this->service))->addKey('example.com', 'vito-web-1', 'v=DKIM1; k=rsa; p='.sendmailPublicKey(), MailState::KEY_ACTIVE);
    SSH::fake(sendmailGenerateOutput('vito-web-1-202612', key: sendmailPublicKey('b')));

    $this->actingAs($this->user)
        ->post(sendmailAction('rotate-dkim-key'), ['domain' => 'example.com', 'selector' => 'vito-web-1-202612'])
        ->assertSessionDoesntHaveErrors();

    SSH::assertNotExecutedContains('SigningTable > /dev/null');

    $state = new MailState($this->service->fresh());
    expect($state->activeKey('example.com')['selector'])->toBe('vito-web-1')
        ->and($state->key('example.com', 'vito-web-1-202612')['status'])->toBe(MailState::KEY_PENDING);
});

test('rotating rejects a selector that is already used', function () {
    (new MailState($this->service))->addKey('example.com', 'vito-web-1', 'v=DKIM1; k=rsa; p='.sendmailPublicKey(), MailState::KEY_ACTIVE);
    SSH::fake();

    $this->actingAs($this->user)
        ->post(sendmailAction('rotate-dkim-key'), ['domain' => 'example.com', 'selector' => 'vito-web-1'])
        ->assertSessionHasErrors('selector');
});

test('activating checks the DNS record first', function () {
    $state = new MailState($this->service);
    $state->addKey('example.com', 'vito-web-1', 'v=DKIM1; k=rsa; p='.sendmailPublicKey(), MailState::KEY_ACTIVE);
    $state->addKey('example.com', 'vito-new', 'v=DKIM1; k=rsa; p='.sendmailPublicKey('b'), MailState::KEY_PENDING);

    // The record is not published yet.
    SSH::fake(sendmailDnsOutput(['TXT vito-new._domainkey.example.com' => []], ['example.com vito-new' => sendmailKeyFile('vito-new', key: sendmailPublicKey('b'))], null));

    $this->actingAs($this->user)
        ->post(sendmailAction('activate-dkim-key'), ['key' => Dkim::recordName('vito-new', 'example.com')])
        ->assertSessionHasErrors('key');

    expect((new MailState($this->service->fresh()))->activeKey('example.com')['selector'])->toBe('vito-web-1');
});

test('activating switches signing and retires the old key', function () {
    $state = new MailState($this->service);
    $state->addKey('example.com', 'vito-web-1', 'v=DKIM1; k=rsa; p='.sendmailPublicKey(), MailState::KEY_ACTIVE);
    $state->addKey('example.com', 'vito-new', 'v=DKIM1; k=rsa; p='.sendmailPublicKey('b'), MailState::KEY_PENDING);

    SSH::fake(sendmailDnsOutput(
        ['TXT vito-new._domainkey.example.com' => ['"v=DKIM1; k=rsa; p='.sendmailPublicKey('b').'"']],
        ['example.com vito-new' => sendmailKeyFile('vito-new', key: sendmailPublicKey('b'))],
        null
    ));

    $this->actingAs($this->user)
        ->post(sendmailAction('activate-dkim-key'), ['key' => Dkim::recordName('vito-new', 'example.com')])
        ->assertSessionDoesntHaveErrors()
        ->assertSessionHas('success');

    SSH::assertExecutedContains('sendmail_remove_first_field /etc/opendkim/SigningTable "*@$DOMAIN"');

    $fresh = new MailState($this->service->fresh());
    expect($fresh->activeKey('example.com')['selector'])->toBe('vito-new')
        ->and($fresh->key('example.com', 'vito-web-1')['status'])->toBe(MailState::KEY_RETIRED);
});

test('deleting a key requires confirmation', function () {
    (new MailState($this->service))->addKey('example.com', 'vito-web-1', 'v=DKIM1; k=rsa; p='.sendmailPublicKey(), MailState::KEY_ACTIVE);
    SSH::fake();

    $this->actingAs($this->user)
        ->post(sendmailAction('delete-dkim-key'), ['key' => 'vito-web-1._domainkey.example.com'])
        ->assertSessionHasErrors('confirm');

    expect((new MailState($this->service->fresh()))->hasKeys())->toBeTrue();
    expect(SSH::getExecutedCommands())->toBe([]);
});

test('deletes all keys after confirmation', function () {
    $state = new MailState($this->service);
    $state->addKey('example.com', 'vito-web-1', 'v=DKIM1; k=rsa; p='.sendmailPublicKey(), MailState::KEY_ACTIVE);
    $state->addKey('example.org', 'vito-web-1', 'v=DKIM1; k=rsa; p='.sendmailPublicKey(), MailState::KEY_ACTIVE);
    SSH::fake();

    $this->actingAs($this->user)
        ->post(sendmailAction('delete-dkim-key'), ['key' => 'All keys on this server', 'confirm' => true])
        ->assertSessionDoesntHaveErrors();

    SSH::assertExecutedContains('sudo rm -f "$KEY_DIR/$SELECTOR.private" "$KEY_DIR/$SELECTOR.txt"');
    expect((new MailState($this->service->fresh()))->hasKeys())->toBeFalse();
});
