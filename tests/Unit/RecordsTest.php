<?php

use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions\GenerateDkimKey;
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
