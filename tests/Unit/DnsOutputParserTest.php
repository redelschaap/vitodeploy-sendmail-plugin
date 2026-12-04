<?php

use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Dmarc;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Dns\DnsOutputParser;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Spf;

/*
 * tests/fixtures/dns-lookup-output.txt is real output of views/ssh/dns-lookup.blade.php,
 * captured on Ubuntu 24.04 (bind9-dnsutils, netcat-openbsd) without outgoing port 25.
 */
function sendmailFixture(): string
{
    return (string) file_get_contents(__DIR__.'/../fixtures/dns-lookup-output.txt');
}

test('parses real dig output', function () {
    $dns = DnsOutputParser::parse(sendmailFixture());

    $txt = $dns->get('TXT', 'gmail.com')->records;
    expect(Spf::records($txt))->toBe(['v=spf1 redirect=_spf.google.com'])
        ->and(Dmarc::records($dns->get('TXT', '_dmarc.gmail.com')->records))->toHaveCount(1)
        ->and($dns->get('PTR', '1.1.1.1')->records)->toBe(['one.one.one.one'])
        ->and($dns->get('A', 'one.one.one.one')->records)->toContain('1.1.1.1')
        ->and($dns->get('MX', 'gmail.com')->records)->toContain('gmail-smtp-in.l.google.com');
});

test('an unknown name is an empty answer, not a failure', function () {
    preg_match('/Q TXT (nonexistent-\S+)/', sendmailFixture(), $m);
    $answer = DnsOutputParser::parse(sendmailFixture())->get('TXT', $m[1]);

    expect($answer->failed)->toBeFalse()
        ->and($answer->isEmpty())->toBeTrue();
});

test('missing key files and a blocked port 25 are recognized', function () {
    $dns = DnsOutputParser::parse(sendmailFixture());

    expect($dns->hasKeyFile('example.test', 'missing'))->toBeTrue()
        ->and($dns->keyFile('example.test', 'missing'))->toBeNull()
        ->and($dns->port25()['rc'])->toBe(1)
        ->and($dns->port25()['output'])->toContain('timed out');
});
