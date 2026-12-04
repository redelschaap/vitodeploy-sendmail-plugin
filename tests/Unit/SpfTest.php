<?php

use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Dns\DnsAnswer;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Dns\DnsResults;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Spf;

require_once __DIR__.'/../Helpers.php';

/**
 * @param  array<string, array<int, string>>  $records
 */
function sendmailSpfDns(array $records = []): DnsResults
{
    $dns = new DnsResults;
    foreach ($records as $query => $values) {
        [$type, $name] = explode(' ', $query, 2);
        $dns->put($type, $name, new DnsAnswer($values));
    }

    return $dns;
}

test('finds SPF records among TXT records', function () {
    expect(Spf::records(['google-site-verification=abc', 'v=spf1 -all', 'V=SPF1 ip4:1.2.3.4 ~all', 'v=spf10']))
        ->toBe(['v=spf1 -all', 'V=SPF1 ip4:1.2.3.4 ~all']);
});

test('ip4 mechanism with and without CIDR', function () {
    $dns = sendmailSpfDns();

    expect(Spf::evaluate('v=spf1 ip4:192.0.2.10 -all', '192.0.2.10', 'example.com', $dns)['result'])->toBe(Spf::PASS)
        ->and(Spf::evaluate('v=spf1 ip4:192.0.2.0/24 -all', '192.0.2.10', 'example.com', $dns)['result'])->toBe(Spf::PASS)
        ->and(Spf::evaluate('v=spf1 ip4:198.51.100.0/24 -all', '192.0.2.10', 'example.com', $dns)['result'])->toBe(Spf::FAIL)
        ->and(Spf::evaluate('v=spf1 ip4:198.51.100.0/24 ~all', '192.0.2.10', 'example.com', $dns)['result'])->toBe(Spf::SOFTFAIL)
        ->and(Spf::evaluate('v=spf1 ip4:198.51.100.1', '192.0.2.10', 'example.com', $dns)['result'])->toBe(Spf::NO_MATCH);
});

test('ip6 mechanism only matches IPv6 addresses', function () {
    $dns = sendmailSpfDns();

    expect(Spf::evaluate('v=spf1 ip6:2001:db8::/32 -all', '2001:db8::25', 'example.com', $dns)['result'])->toBe(Spf::PASS)
        ->and(Spf::evaluate('v=spf1 ip6:2001:db8::/32 -all', '192.0.2.10', 'example.com', $dns)['result'])->toBe(Spf::FAIL);
});

test('a and mx mechanisms resolve names', function () {
    $dns = sendmailSpfDns([
        'A example.com' => ['192.0.2.10'],
        'MX example.com' => ['mx1.example.com'],
        'A mx1.example.com' => ['198.51.100.5'],
    ]);

    expect(Spf::evaluate('v=spf1 a -all', '192.0.2.10', 'example.com', $dns)['result'])->toBe(Spf::PASS)
        ->and(Spf::evaluate('v=spf1 mx -all', '198.51.100.5', 'example.com', $dns)['result'])->toBe(Spf::PASS)
        ->and(Spf::evaluate('v=spf1 mx -all', '192.0.2.10', 'example.com', $dns)['result'])->toBe(Spf::FAIL)
        ->and(Spf::evaluate('v=spf1 a/24 -all', '192.0.2.99', 'example.com', $dns)['result'])->toBe(Spf::PASS);
});

test('include is followed one level deep', function () {
    $dns = sendmailSpfDns([
        'TXT _spf.provider.test' => ['v=spf1 ip4:192.0.2.0/24 -all'],
    ]);

    $result = Spf::evaluate('v=spf1 include:_spf.provider.test -all', '192.0.2.10', 'example.com', $dns);

    expect($result['result'])->toBe(Spf::PASS)
        ->and($result['via'])->toBe('include:_spf.provider.test');
});

test('include that does not cover the IP falls through to all', function () {
    $dns = sendmailSpfDns([
        'TXT _spf.provider.test' => ['v=spf1 ip4:198.51.100.0/24 -all'],
    ]);

    expect(Spf::evaluate('v=spf1 include:_spf.provider.test ~all', '192.0.2.10', 'example.com', $dns)['result'])
        ->toBe(Spf::SOFTFAIL);
});

test('nested includes make the result unknown', function () {
    $dns = sendmailSpfDns([
        'TXT _spf.provider.test' => ['v=spf1 include:_spf2.provider.test -all'],
    ]);

    $result = Spf::evaluate('v=spf1 include:_spf.provider.test ~all', '192.0.2.10', 'example.com', $dns);

    expect($result['result'])->toBe(Spf::UNKNOWN)
        ->and(implode(' ', $result['notes']))->toContain('Nested');
});

test('an unknown include does not make an explicit ip4 uncertain', function () {
    $dns = sendmailSpfDns([
        'TXT _spf.provider.test' => ['v=spf1 include:_spf2.provider.test -all'],
    ]);

    // If the unknown include matched, the result would be pass as well.
    expect(Spf::evaluate('v=spf1 include:_spf.provider.test ip4:192.0.2.10 ~all', '192.0.2.10', 'example.com', $dns)['result'])
        ->toBe(Spf::PASS)
        // ...but it does make a fail uncertain, because the include could have passed.
        ->and(Spf::evaluate('v=spf1 include:_spf.provider.test ~all', '192.0.2.10', 'example.com', $dns)['result'])
        ->toBe(Spf::UNKNOWN)
        // A "-" term that cannot be evaluated makes everything after it uncertain.
        ->and(Spf::evaluate('v=spf1 -exists:%{i}.bl.test ip4:192.0.2.10 ~all', '192.0.2.10', 'example.com', $dns)['result'])
        ->toBe(Spf::UNKNOWN);
});

test('missing answers make the result pending and are listed', function () {
    $dns = sendmailSpfDns();

    $result = Spf::evaluate('v=spf1 include:_spf.provider.test mx ~all', '192.0.2.10', 'example.com', $dns);

    expect($result['result'])->toBe(Spf::PENDING)
        ->and($dns->missing())->toContain(['type' => 'TXT', 'name' => '_spf.provider.test'])
        ->and($dns->missing())->toContain(['type' => 'MX', 'name' => 'example.com']);
});

test('redirect is followed when there is no all', function () {
    $dns = sendmailSpfDns(['TXT _spf.example.net' => ['v=spf1 ip4:192.0.2.10 -all']]);

    expect(Spf::evaluate('v=spf1 redirect=_spf.example.net', '192.0.2.10', 'example.com', $dns)['result'])->toBe(Spf::PASS);
});

test('exists, ptr and macros are not evaluated', function () {
    $dns = sendmailSpfDns();

    expect(Spf::evaluate('v=spf1 exists:%{i}.spf.example.com -all', '192.0.2.10', 'example.com', $dns)['result'])->toBe(Spf::UNKNOWN)
        ->and(Spf::evaluate('v=spf1 ptr -all', '192.0.2.10', 'example.com', $dns)['result'])->toBe(Spf::UNKNOWN);
});

test('adds mechanisms before all, keeping the rest', function () {
    expect(Spf::withMechanisms('v=spf1 include:_spf.google.com ~all', ['ip4:192.0.2.10']))
        ->toBe('v=spf1 include:_spf.google.com ip4:192.0.2.10 ~all')
        ->and(Spf::withMechanisms('v=spf1 mx redirect=_spf.example.net', ['ip4:192.0.2.10']))
        ->toBe('v=spf1 mx ip4:192.0.2.10 redirect=_spf.example.net')
        ->and(Spf::withMechanisms('v=spf1 mx', ['ip4:192.0.2.10']))
        ->toBe('v=spf1 mx ip4:192.0.2.10')
        ->and(Spf::withMechanisms('v=spf1 ip4:192.0.2.10 -all', ['ip4:192.0.2.10']))
        ->toBe('v=spf1 ip4:192.0.2.10 -all');
});

test('counts DNS lookups', function () {
    expect(Spf::lookupCount('v=spf1 a mx include:a.test include:b.test ip4:1.2.3.4 redirect=c.test'))->toBe(5);
});
