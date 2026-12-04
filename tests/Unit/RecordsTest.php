<?php

use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions\GenerateDkimKey;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions\SendTestMail;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Dkim;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Dmarc;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Rules;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Txt;

require_once __DIR__.'/../Helpers.php';

test('parses the opendkim-genkey key file', function () {
    $record = Dkim::parseKeyFile(sendmailKeyFile());

    expect($record)->toStartWith('v=DKIM1; h=sha256; k=rsa; p=MIIB')
        ->and(Dkim::publicKey((string) $record))->toBe(sendmailPublicKey());
});

test('extracts the key from the generate script output', function () {
    $output = "some apt noise\n::VITO-SENDMAIL-KEY-BEGIN\n".sendmailKeyFile()."\n::VITO-SENDMAIL-KEY-END\n";

    expect(Dkim::publicKey((string) GenerateDkimKey::extractRecord($output)))->toBe(sendmailPublicKey())
        ->and(GenerateDkimKey::extractRecord('nothing here'))->toBeNull();
});

test('splits long TXT values into strings of at most 255 characters', function () {
    $value = str_repeat('a', 600);
    $parts = Txt::split($value);

    expect($parts)->toHaveCount(3)
        ->and(strlen($parts[0]))->toBe(255)
        ->and(strlen($parts[2]))->toBe(90)
        ->and(Txt::quoted('abc'))->toBe('"abc"')
        ->and(Txt::joinQuoted(Txt::quoted($value)))->toBe($value);
});

test('joins dig +short TXT output', function () {
    expect(Txt::joinQuoted('"v=DKIM1; k=rsa; " "p=ABC" "DEF"'))->toBe('v=DKIM1; k=rsa; p=ABCDEF')
        ->and(Txt::joinQuoted('"a\"b"'))->toBe('a"b');
});

test('validates DMARC records', function () {
    expect(Dmarc::validate('v=DMARC1; p=none; rua=mailto:dmarc@example.com'))->toBe([])
        ->and(Dmarc::validate('v=DMARC1; p=reject; pct=100; adkim=s; aspf=r; fo=1:d; rua=mailto:a@example.com,mailto:b@example.net!10m'))->toBe([])
        ->and(Dmarc::validate('v=DMARC1; rua=mailto:dmarc@example.com'))->not->toBe([])
        ->and(Dmarc::validate('v=DMARC1; p=block'))->not->toBe([])
        ->and(Dmarc::validate('v=DMARC1; p=none; rua=dmarc@example.com'))->not->toBe([])
        ->and(Dmarc::validate('p=none; v=DMARC1'))->not->toBe([])
        ->and(Dmarc::validate('v=DMARC1; p=none; pct=150'))->not->toBe([]);
});

test('validates domains, selectors and email addresses strictly', function (string $value, bool $domain, bool $selector) {
    expect(Rules::isDomain($value))->toBe($domain)
        ->and(Rules::isSelector($value))->toBe($selector);
})->with([
    ['example.com', true, false],
    ['mail.kraamdiner.nl', true, false],
    ['xn--bcher-kva.example', true, false],
    ['vito-web-1', false, true],
    ['Example.com', false, false],
    ['example.com.', false, false],
    ['-bad.example.com', false, false],
    ['ex ample.com', false, false],
    ['example.com;rm -rf /', false, false],
    ['$(reboot).example.com', false, false],
    ['vito_web', false, false],
    ['-vito', false, false],
    ['localhost', false, true],
]);

test('validates email addresses', function () {
    expect(Rules::isEmail('test@example.com'))->toBeTrue()
        ->and(Rules::isEmail('first.last+tag@mail.example.com'))->toBeTrue()
        ->and(Rules::isEmail("test@example.com\nBcc: x@example.com"))->toBeFalse()
        ->and(Rules::isEmail('test@example.com -X/tmp/log'))->toBeFalse()
        ->and(Rules::isEmail('"quoted"@example.com'))->toBeFalse()
        ->and(Rules::isEmail('a..b@example.com'))->toBeFalse();
});

test('derives the default selector from the server name', function () {
    expect(Rules::defaultSelector('Web 1'))->toBe('vito-web-1')
        ->and(Rules::defaultSelector('Ünïcode_Server!!'))->toBe('vito-unicode-server')
        ->and(Rules::defaultSelector('***'))->toBe('vito')
        ->and(Rules::isSelector(Rules::defaultSelector(str_repeat('long name ', 20))))->toBeTrue();
});

test('parses the test mail output', function () {
    $output = implode("\n", [
        '::VITO-SENDMAIL MESSAGE-ID <vito-test-1@mail.example.com>',
        '::VITO-SENDMAIL QUEUE-ID 4AbC12',
        '::VITO-SENDMAIL LOG',
        'Dec  4 12:00:00 web-1 postfix/pickup[1]: 4AbC12: uid=1000 from=<test@example.com>',
        'Dec  4 12:00:01 web-1 postfix/smtp[2]: 4AbC12: to=<you@gmail.com>, relay=gmail-smtp-in.l.google.com[142.250.0.26]:25, status=sent (250 2.0.0 OK  1733313601 x1-20020a)',
        '::VITO-SENDMAIL END',
    ]);

    $result = SendTestMail::parseOutput($output);

    expect($result['status'])->toBe('sent')
        ->and($result['queue_id'])->toBe('4AbC12')
        ->and($result['summary'])->toContain('250 2.0.0 OK')
        ->and($result['log'])->toContain('status=sent');

    $deferred = SendTestMail::parseOutput(str_replace('status=sent (250 2.0.0 OK  1733313601 x1-20020a)', 'status=deferred (connect to gmail-smtp-in.l.google.com[142.250.0.26]:25: Connection timed out)', $output));
    expect($deferred['status'])->toBe('deferred')
        ->and($deferred['summary'])->toContain('Connection timed out');

    expect(SendTestMail::parseOutput("::VITO-SENDMAIL QUEUE-ID \n::VITO-SENDMAIL LOG\n::VITO-SENDMAIL END")['status'])->toBe('unknown');
});
