<?php

use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Dns\DnsCheck;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Dns\DnsOutputParser;

require_once __DIR__.'/../Helpers.php';

const SENDMAIL_IP = '192.0.2.10';

/**
 * Answers for a fully correct setup of example.com on mail.example.com / 192.0.2.10.
 *
 * @return array<string, array<int, string>>
 */
function sendmailGoodAnswers(): array
{
    $key = sendmailPublicKey();

    return [
        'TXT vito-web-1._domainkey.example.com' => ['"v=DKIM1; h=sha256; k=rsa; " "p='.substr($key, 0, 200).'" "'.substr($key, 200).'"'],
        'TXT example.com' => ['"google-site-verification=abc"', '"v=spf1 mx ip4:'.SENDMAIL_IP.' ~all"'],
        'MX example.com' => ['10 mx.mailhost.test.'],
        'A mx.mailhost.test' => ['198.51.100.25'],
        'TXT _dmarc.example.com' => ['"v=DMARC1; p=quarantine; rua=mailto:dmarc@example.com"'],
        'A mail.example.com' => [SENDMAIL_IP],
        'PTR '.SENDMAIL_IP => ['mail.example.com.'],
    ];
}

/**
 * @param  array<string, array<int, string>|null>  $overrides  null removes the answer (= empty result)
 * @return array{results: array<int, array<string, mixed>>, facts: array<string, mixed>}
 */
function sendmailRunCheck(array $overrides = [], array $keyFiles = ['example.com vito-web-1' => 'default'], ?int $port25 = 0, string $status = 'active'): array
{
    $answers = sendmailGoodAnswers();
    foreach ($overrides as $query => $lines) {
        $answers[$query] = $lines ?? [];
    }

    $keyFiles = array_map(fn ($c) => $c === 'default' ? sendmailKeyFile() : $c, $keyFiles);

    $dns = DnsOutputParser::parse(sendmailDnsOutput($answers, $keyFiles, $port25));

    $check = new DnsCheck(
        ['example.com' => [['selector' => 'vito-web-1', 'status' => $status, 'public_key' => sendmailPublicKey()]]],
        SENDMAIL_IP,
        null,
        'mail.example.com',
    );

    return $check->evaluate($dns, final: true);
}

/**
 * @param  array{results: array<int, array<string, mixed>>}  $report
 * @return array<string, mixed>
 */
function sendmailResult(array $report, string $check): array
{
    foreach ($report['results'] as $result) {
        if ($result['check'] === $check) {
            return $result;
        }
    }

    throw new RuntimeException("No result for $check");
}

test('a correct setup is OK everywhere', function () {
    $report = sendmailRunCheck();

    foreach ($report['results'] as $result) {
        expect($result['status'])->toBe(DnsCheck::OK, $result['label'].': '.$result['message']);
    }

    expect($report['results'])->toHaveCount(6);
});

test('the parser handles dig output, comments and failures', function () {
    $output = sendmailDnsOutput(['TXT example.com' => ['"v=spf1 -all"']])
        ."::VITO-SENDMAIL Q TXT broken.test\n;; communications error to 1.1.1.1#53: timed out\n;; no servers could be reached\n::VITO-SENDMAIL RC 9\n";

    $dns = DnsOutputParser::parse($output);

    expect($dns->get('TXT', 'example.com')->records)->toBe(['v=spf1 -all'])
        ->and($dns->get('TXT', 'broken.test')->failed)->toBeTrue()
        ->and($dns->get('TXT', 'broken.test')->error)->toContain('timed out')
        ->and($dns->port25()['rc'])->toBe(0);
});

test('DKIM: missing record is an error', function () {
    $result = sendmailResult(sendmailRunCheck(['TXT vito-web-1._domainkey.example.com' => null]), 'dkim');

    expect($result['status'])->toBe(DnsCheck::ERROR)
        ->and($result['message'])->toContain('No DKIM TXT record');
});

test('DKIM: missing record for a pending key is only a warning', function () {
    $result = sendmailResult(sendmailRunCheck(['TXT vito-web-1._domainkey.example.com' => null], status: 'pending'), 'dkim');

    expect($result['status'])->toBe(DnsCheck::WARNING);
});

test('DKIM: a different key in DNS is an error', function () {
    $result = sendmailResult(sendmailRunCheck(['TXT vito-web-1._domainkey.example.com' => ['"v=DKIM1; k=rsa; p='.sendmailPublicKey('b').'"']]), 'dkim');

    expect($result['status'])->toBe(DnsCheck::ERROR)
        ->and($result['message'])->toContain('does not match');
});

test('DKIM: a truncated key in DNS is an error', function () {
    $result = sendmailResult(sendmailRunCheck(['TXT vito-web-1._domainkey.example.com' => ['"v=DKIM1; k=rsa; p='.substr(sendmailPublicKey(), 0, 255).'"']]), 'dkim');

    expect($result['status'])->toBe(DnsCheck::ERROR);
});

test('DKIM: the key on the server is the reference, not the stored copy', function () {
    $result = sendmailResult(sendmailRunCheck(keyFiles: ['example.com vito-web-1' => sendmailKeyFile(key: sendmailPublicKey('b'))]), 'dkim');

    expect($result['status'])->toBe(DnsCheck::ERROR);
});

test('DKIM: a missing key file is an error', function () {
    $result = sendmailResult(sendmailRunCheck(keyFiles: ['example.com vito-web-1' => null]), 'dkim');

    expect($result['status'])->toBe(DnsCheck::ERROR)
        ->and($result['message'])->toContain('missing on the server');
});

test('DKIM: a failing lookup is a warning, not an error', function () {
    $output = sendmailDnsOutput(array_diff_key(sendmailGoodAnswers(), ['TXT vito-web-1._domainkey.example.com' => 1]), ['example.com vito-web-1' => sendmailKeyFile()])
        ."::VITO-SENDMAIL Q TXT vito-web-1._domainkey.example.com\n;; connection timed out; no servers could be reached\n::VITO-SENDMAIL RC 9\n";

    $check = new DnsCheck(['example.com' => [['selector' => 'vito-web-1', 'status' => 'active']]], SENDMAIL_IP, null, 'mail.example.com');
    $result = sendmailResult($check->evaluate(DnsOutputParser::parse($output), final: true), 'dkim');

    expect($result['status'])->toBe(DnsCheck::WARNING);
});

test('SPF: missing record is an error with a new record as proposal', function () {
    $report = sendmailRunCheck(['TXT example.com' => ['"google-site-verification=abc"']]);
    $result = sendmailResult($report, 'spf');

    expect($result['status'])->toBe(DnsCheck::ERROR)
        ->and($result['record'])->toBe('v=spf1 ip4:'.SENDMAIL_IP.' ~all')
        ->and($report['facts']['spf']['example.com']['records'])->toBe([]);
});

test('SPF: multiple records are an error', function () {
    $result = sendmailResult(sendmailRunCheck(['TXT example.com' => ['"v=spf1 mx ~all"', '"v=spf1 ip4:'.SENDMAIL_IP.' ~all"']]), 'spf');

    expect($result['status'])->toBe(DnsCheck::ERROR)
        ->and($result['message'])->toContain('Only one SPF record');
});

test('SPF: a record that does not cover the server gets a merged proposal', function () {
    $report = sendmailRunCheck(['TXT example.com' => ['"v=spf1 include:_spf.google.com ~all"'], 'TXT _spf.google.com' => ['"v=spf1 ip4:35.190.247.0/24 ~all"']]);
    $result = sendmailResult($report, 'spf');

    expect($result['status'])->toBe(DnsCheck::ERROR)
        ->and($result['record'])->toBe('v=spf1 include:_spf.google.com ip4:'.SENDMAIL_IP.' ~all')
        ->and($report['facts']['spf']['example.com']['proposal'])->toBe('v=spf1 include:_spf.google.com ip4:'.SENDMAIL_IP.' ~all');
});

test('SPF: an include that covers the server is OK', function () {
    $result = sendmailResult(sendmailRunCheck(['TXT example.com' => ['"v=spf1 include:spf.example.net -all"'], 'TXT spf.example.net' => ['"v=spf1 ip4:192.0.2.0/24 -all"']]), 'spf');

    expect($result['status'])->toBe(DnsCheck::OK)
        ->and($result['message'])->toContain('include:spf.example.net');
});

test('SPF: a nested include gives a warning, not a verdict', function () {
    $result = sendmailResult(sendmailRunCheck([
        'TXT example.com' => ['"v=spf1 include:spf.example.net -all"'],
        'TXT spf.example.net' => ['"v=spf1 include:spf2.example.net -all"'],
    ]), 'spf');

    expect($result['status'])->toBe(DnsCheck::WARNING)
        ->and($result['message'])->toContain('Could not determine');
});

test('SPF: a missing include answer is reported as an incomplete lookup', function () {
    $result = sendmailResult(sendmailRunCheck(['TXT example.com' => ['"v=spf1 include:spf.example.net -all"']]), 'spf');

    expect($result['status'])->toBe(DnsCheck::WARNING)
        ->and($result['message'])->toContain('did not complete');
});

test('DMARC: missing record is a warning with a proposal', function () {
    $report = sendmailRunCheck(['TXT _dmarc.example.com' => null]);
    $result = sendmailResult($report, 'dmarc');

    expect($result['status'])->toBe(DnsCheck::WARNING)
        ->and($result['record'])->toBe('v=DMARC1; p=none; rua=mailto:dmarc-reports@example.com')
        ->and($report['facts']['dmarc']['example.com'])->toBeNull();
});

test('DMARC: an invalid record is an error and is kept as the existing record', function () {
    $report = sendmailRunCheck(['TXT _dmarc.example.com' => ['"v=DMARC1; p=blocked"']]);

    expect(sendmailResult($report, 'dmarc')['status'])->toBe(DnsCheck::ERROR)
        ->and($report['facts']['dmarc']['example.com'])->toBe('v=DMARC1; p=blocked');
});

test('PTR: missing reverse DNS is an error that points to the hosting provider', function () {
    $result = sendmailResult(sendmailRunCheck(['PTR '.SENDMAIL_IP => null]), 'ptr');

    expect($result['status'])->toBe(DnsCheck::ERROR)
        ->and($result['message'])->toContain('hosting provider');
});

test('PTR: a name that does not resolve back is an error', function () {
    $result = sendmailResult(sendmailRunCheck(['PTR '.SENDMAIL_IP => ['static.10.2.0.192.provider.test.'], 'A static.10.2.0.192.provider.test' => ['203.0.113.1']]), 'ptr');

    expect($result['status'])->toBe(DnsCheck::ERROR)
        ->and($result['message'])->toContain('not forward-confirmed');
});

test('PTR: a forward-confirmed name other than myhostname is a warning', function () {
    $result = sendmailResult(sendmailRunCheck(['PTR '.SENDMAIL_IP => ['server1.provider.test.'], 'A server1.provider.test' => [SENDMAIL_IP]]), 'ptr');

    expect($result['status'])->toBe(DnsCheck::WARNING)
        ->and($result['message'])->toContain('myhostname is mail.example.com');
});

test('hostname: myhostname must resolve to the server IP', function () {
    expect(sendmailResult(sendmailRunCheck(['A mail.example.com' => null]), 'hostname')['status'])->toBe(DnsCheck::ERROR)
        ->and(sendmailResult(sendmailRunCheck(['A mail.example.com' => ['203.0.113.9']]), 'hostname')['status'])->toBe(DnsCheck::ERROR);
});

test('hostname: a name without domain is an error', function () {
    $check = new DnsCheck([], SENDMAIL_IP, null, 'web-1');
    $report = $check->evaluate(DnsOutputParser::parse(sendmailDnsOutput([])), final: true);

    expect(sendmailResult($report, 'hostname')['status'])->toBe(DnsCheck::ERROR);
});

test('port 25: blocked outgoing port is an error with an explanation', function () {
    $result = sendmailResult(sendmailRunCheck(port25: 1), 'port25');

    expect($result['status'])->toBe(DnsCheck::ERROR)
        ->and($result['message'])->toContain('block outgoing port 25');
});

test('IPv6 is checked when the server sends over IPv6', function () {
    $answers = sendmailGoodAnswers();
    $answers['TXT example.com'] = ['"v=spf1 ip4:'.SENDMAIL_IP.' ~all"'];
    $answers['AAAA mail.example.com'] = ['2001:db8::25'];
    $answers['PTR 2001:db8::25'] = ['mail.example.com.'];

    $check = new DnsCheck(
        ['example.com' => [['selector' => 'vito-web-1', 'status' => 'active']]],
        SENDMAIL_IP,
        '2001:db8::25',
        'mail.example.com',
    );
    $report = $check->evaluate(DnsOutputParser::parse(sendmailDnsOutput($answers, ['example.com vito-web-1' => sendmailKeyFile()])), final: true);
    $spf = sendmailResult($report, 'spf');

    expect($spf['status'])->toBe(DnsCheck::ERROR)
        ->and($spf['message'])->toContain('2001:db8::25')
        ->and($spf['record'])->toBe('v=spf1 ip4:'.SENDMAIL_IP.' ip6:2001:db8::25 ~all');
});
