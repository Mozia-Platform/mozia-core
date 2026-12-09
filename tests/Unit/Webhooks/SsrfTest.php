<?php

/*
 * §10 SSRF-safe transport — exercises the REAL IpAddressPolicy and the REAL
 * SafeCurlWebhookTransport parse/resolve/deny path with a stubbed DnsResolver fed controlled IP
 * sets. No real DNS, no connection, no external traffic. WRITTEN, NOT EXECUTED in this phase.
 */

use App\Services\Webhooks\Transport\DnsResolver;
use App\Services\Webhooks\Transport\IpAddressPolicy;
use App\Services\Webhooks\Transport\SafeCurlWebhookTransport;
use App\Services\Webhooks\Transport\WebhookDestinationException;

/** A DnsResolver that returns a fixed map, and passes literal IPs through. */
function stubResolver(array $map): DnsResolver
{
    return new class($map) implements DnsResolver
    {
        public function __construct(private array $map) {}

        public function resolve(string $host): array
        {
            if (array_key_exists($host, $this->map)) {
                return $this->map[$host];
            }
            $literal = trim($host, '[]');

            return filter_var($literal, FILTER_VALIDATE_IP) !== false ? [$literal] : [];
        }
    };
}

function transportWith(array $map): SafeCurlWebhookTransport
{
    return new SafeCurlWebhookTransport(stubResolver($map), new IpAddressPolicy(false, []));
}

// ---- IpAddressPolicy direct denial table -----------------------------------------------------

dataset('blocked ips', [
    'loopback v4' => ['127.0.0.1'],
    'loopback v4 high' => ['127.255.255.254'],
    'loopback v6' => ['::1'],
    'private 10/8' => ['10.0.0.5'],
    'private 172.16/12' => ['172.16.9.9'],
    'private 192.168/16' => ['192.168.1.1'],
    'link-local' => ['169.254.0.9'],
    'aws/gcp metadata' => ['169.254.169.254'],
    'v6 link-local' => ['fe80::1'],
    'ula fc00' => ['fc00::1'],
    'ula fd00' => ['fd00::1'],
    'v6 metadata' => ['fd00:ec2::254'],
    'unspecified v4' => ['0.0.0.0'],
    'unspecified v6' => ['::'],
    'broadcast' => ['255.255.255.255'],
    'multicast v4' => ['224.0.0.1'],
    'multicast v6' => ['ff02::1'],
    'cgnat' => ['100.64.0.1'],
    'mapped loopback' => ['::ffff:127.0.0.1'],
    'mapped private' => ['::ffff:10.0.0.1'],
    'mapped metadata' => ['::ffff:169.254.169.254'],
    'mapped loopback hex' => ['::ffff:7f00:1'],
    'nat64 loopback' => ['64:ff9b::7f00:1'],
    'nat64 private' => ['64:ff9b::a00:1'],
    'invalid string' => ['not-an-ip'],
    'empty string' => [''],
]);

it('blocks every private/loopback/link-local/metadata/mapped/nat64/invalid address', function (string $ip) {
    expect((new IpAddressPolicy(false, []))->isBlocked($ip))->toBeTrue();
})->with('blocked ips');

dataset('allowed public ips', [
    'example.com' => ['93.184.216.34'],
    'google dns' => ['8.8.8.8'],
    'cloudflare' => ['1.1.1.1'],
    'public v6' => ['2606:2800:220:1:248:1893:25c8:1946'],
]);

it('allows public routable addresses', function (string $ip) {
    expect((new IpAddressPolicy(false, []))->isBlocked($ip))->toBeFalse();
})->with('allowed public ips');

it('honours the operator allowlist BEFORE denial (operator-controlled only)', function () {
    $cidr = new IpAddressPolicy(false, ['10.0.0.0/8']);
    expect($cidr->isBlocked('10.1.2.3'))->toBeFalse()       // explicitly allowed CIDR
        ->and($cidr->isBlocked('192.168.1.1'))->toBeTrue()  // not in the allowlist, still blocked
        ->and($cidr->isBlocked('garbage'))->toBeTrue();     // invalid never allowed

    $allowPrivate = new IpAddressPolicy(true, []);
    expect($allowPrivate->isBlocked('127.0.0.1'))->toBeFalse()
        ->and($allowPrivate->isBlocked('not-an-ip'))->toBeTrue();
});

it('assertAllowed throws WebhookDestinationException with a safe reason', function () {
    (new IpAddressPolicy(false, []))->assertAllowed('127.0.0.1');
})->throws(WebhookDestinationException::class);

// ---- Transport destination validation --------------------------------------------------------

it('allows a public https destination', function () {
    $t = transportWith(['good.example.com' => ['93.184.216.34']]);

    $t->assertDestinationAllowed('https://good.example.com/hook');
})->throwsNoExceptions();

dataset('rejected destinations', [
    'non-https scheme' => ['http://good.example.com/h', ['good.example.com' => ['93.184.216.34']]],
    'port not allowed' => ['https://good.example.com:8443/h', ['good.example.com' => ['93.184.216.34']]],
    'embedded credentials' => ['https://user:pass@good.example.com/h', ['good.example.com' => ['93.184.216.34']]],
    'resolves loopback' => ['https://loop.example.com/h', ['loop.example.com' => ['127.0.0.1']]],
    'resolves private' => ['https://p.example.com/h', ['p.example.com' => ['10.0.0.5']]],
    'resolves link-local' => ['https://l.example.com/h', ['l.example.com' => ['169.254.0.9']]],
    'resolves metadata' => ['https://m.example.com/h', ['m.example.com' => ['169.254.169.254']]],
    'resolves unspecified' => ['https://u.example.com/h', ['u.example.com' => ['0.0.0.0']]],
    'resolves mapped loopback' => ['https://mp.example.com/h', ['mp.example.com' => ['::ffff:127.0.0.1']]],
    'dns rebinding mixed' => ['https://rb.example.com/h', ['rb.example.com' => ['93.184.216.34', '10.0.0.5']]],
    'empty resolution' => ['https://none.example.com/h', ['none.example.com' => []]],
    'decimal-encoded loopback' => ['https://2130706433/h', ['2130706433' => ['127.0.0.1']]],
    'literal loopback' => ['https://127.0.0.1/h', []],
    'literal private' => ['https://10.0.0.5/h', []],
]);

it('rejects unsafe destinations without connecting', function (string $url, array $map) {
    expect(fn () => transportWith($map)->assertDestinationAllowed($url))
        ->toThrow(WebhookDestinationException::class);
})->with('rejected destinations');

it('surfaces a non-empty safe reason code on rejection', function () {
    try {
        transportWith(['rb.example.com' => ['93.184.216.34', '10.0.0.5']])
            ->assertDestinationAllowed('https://rb.example.com/h');
        $this->fail('expected rejection');
    } catch (WebhookDestinationException $e) {
        expect($e->reasonCode)->toBe('blocked_private_ip');
    }
});
