<?php

namespace App\Services\Webhooks\Transport;

/**
 * Decides whether a concrete, already-resolved IP address may be connected to by the webhook
 * transport. This is the SSRF denylist: loopback, private (RFC1918 / ULA), link-local, cloud
 * metadata, unspecified, reserved, multicast, broadcast, IPv4-mapped IPv6 (unwrapped and
 * re-checked), 6to4/NAT64 (embedded v4 extracted and re-checked), and CGNAT.
 *
 * It defends in depth: PHP's filter_var(FILTER_FLAG_NO_PRIV_RANGE|NO_RES_RANGE) is used as one
 * gate, but it does NOT catch link-local metadata, IPv4-mapped v6, NAT64 or every reserved block,
 * so every range is ALSO matched explicitly against a CIDR table. Either gate flagging an address
 * blocks it (fail closed).
 *
 * An operator allowlist is consulted FIRST: `webhooks.allow_private` lifts the denial entirely,
 * and `webhooks.allow_destinations` (IP or CIDR entries) permits specific private targets. This is
 * operator-controlled configuration only — it is NEVER settable per subscription or by an API user.
 */
final class IpAddressPolicy
{
    /**
     * Blocked IPv4 CIDRs. Covers loopback, this-network, RFC1918 private, CGNAT, link-local
     * (which includes the 169.254.169.254 metadata address), documentation/benchmark reserved,
     * multicast, future-use reserved and broadcast.
     *
     * @var array<int,string>
     */
    private const DENY_V4 = [
        '0.0.0.0/8',          // "this" network / unspecified
        '10.0.0.0/8',         // RFC1918 private
        '100.64.0.0/10',      // CGNAT (RFC6598)
        '127.0.0.0/8',        // loopback
        '169.254.0.0/16',     // link-local (incl. 169.254.169.254 cloud metadata)
        '172.16.0.0/12',      // RFC1918 private
        '192.0.0.0/24',       // IETF protocol assignments
        '192.0.2.0/24',       // TEST-NET-1 documentation
        '192.168.0.0/16',     // RFC1918 private
        '198.18.0.0/15',      // benchmarking
        '198.51.100.0/24',    // TEST-NET-2 documentation
        '203.0.113.0/24',     // TEST-NET-3 documentation
        '224.0.0.0/4',        // multicast
        '240.0.0.0/4',        // reserved (future use), includes 255.255.255.255 broadcast
    ];

    /**
     * Blocked IPv6 CIDRs. Covers unspecified, loopback, ULA private (incl. the fd00:ec2::254
     * metadata address), link-local, discard-only, multicast, NAT64 and the IPv4-mapped /96
     * (addresses in it are additionally unwrapped and re-checked as IPv4).
     *
     * @var array<int,string>
     */
    private const DENY_V6 = [
        '::/128',             // unspecified
        '::1/128',            // loopback
        '::ffff:0:0/96',      // IPv4-mapped (also unwrapped + re-checked)
        '64:ff9b::/96',       // NAT64 well-known prefix (embedded v4 also re-checked)
        '100::/64',           // discard-only
        'fc00::/7',           // ULA private (incl. fd00:ec2::254 metadata)
        'fe80::/10',          // link-local
        'ff00::/8',           // multicast
    ];

    /**
     * @param  bool  $allowPrivate  operator escape hatch: lifts the denylist entirely
     * @param  array<int,string>  $allowDestinations  operator IP/CIDR allowlist (consulted before denial)
     */
    public function __construct(
        private readonly bool $allowPrivate = false,
        private readonly array $allowDestinations = [],
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            (bool) config('mozia.webhooks.allow_private', false),
            array_values(array_filter((array) config('mozia.webhooks.allow_destinations', []))),
        );
    }

    /**
     * True when the transport must NOT connect to this address. A string that is not a valid IP is
     * always blocked (fail closed). The operator allowlist can override the denylist, but a
     * syntactically invalid address is never allowed.
     */
    public function isBlocked(string $ip): bool
    {
        $normalized = $this->normalize($ip);
        if ($normalized === null) {
            return true; // not a parseable IP → never connect
        }

        // Operator allowlist is authoritative over the denylist (operator-controlled only).
        if ($this->isOperatorAllowed($normalized)) {
            return false;
        }

        return $this->isDenied($normalized);
    }

    /**
     * @throws WebhookDestinationException when the address is blocked
     */
    public function assertAllowed(string $ip): void
    {
        if ($this->isBlocked($ip)) {
            throw new WebhookDestinationException('blocked_ip', 'destination address is not permitted');
        }
    }

    private function isDenied(string $ip): bool
    {
        $isV6 = str_contains($ip, ':');

        if ($isV6) {
            // Unwrap an IPv4-mapped (::ffff:a.b.c.d) or NAT64 (64:ff9b::a.b.c.d) address and
            // re-check the embedded IPv4 so a mapped loopback/private can't slip past.
            $embedded = $this->embeddedV4($ip);
            if ($embedded !== null && $this->matchesAny($embedded, self::DENY_V4)) {
                return true;
            }
            if ($this->matchesAny($ip, self::DENY_V6)) {
                return true;
            }
        } elseif ($this->matchesAny($ip, self::DENY_V4)) {
            return true;
        }

        // Second gate: PHP's own private/reserved classification. Belt and suspenders — either
        // gate is sufficient to block.
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return true;
        }

        return false;
    }

    private function isOperatorAllowed(string $ip): bool
    {
        if ($this->allowPrivate) {
            return true;
        }

        foreach ($this->allowDestinations as $entry) {
            $entry = trim((string) $entry);
            if ($entry === '') {
                continue;
            }
            if (str_contains($entry, '/')) {
                if ($this->ipInCidr($ip, $entry)) {
                    return true;
                }
            } elseif (filter_var($entry, FILTER_VALIDATE_IP) !== false && $this->sameIp($ip, $entry)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Canonicalize an address string to its packed-then-presentation form, or null if it is not a
     * valid IP. Normalization collapses alternate textual encodings (e.g. ::ffff:7f00:1 vs
     * ::ffff:127.0.0.1) so CIDR matching is consistent.
     */
    private function normalize(string $ip): ?string
    {
        $ip = trim($ip, " \t\n\r\0\x0B[]");
        if ($ip === '') {
            return null;
        }
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return null;
        }
        $back = @inet_ntop($packed);

        return $back === false ? null : $back;
    }

    /**
     * Return the embedded IPv4 of an IPv4-mapped (::ffff:0:0/96) or NAT64 (64:ff9b::/96) IPv6
     * address, else null.
     */
    private function embeddedV4(string $ip): ?string
    {
        $packed = @inet_pton($ip);
        if ($packed === false || strlen($packed) !== 16) {
            return null;
        }

        $isMapped = substr($packed, 0, 10) === str_repeat("\0", 10) && substr($packed, 10, 2) === "\xff\xff";
        $isNat64 = substr($packed, 0, 4) === "\x00\x64\xff\x9b" && substr($packed, 4, 8) === str_repeat("\0", 8);

        if (! $isMapped && ! $isNat64) {
            return null;
        }

        $v4 = @inet_ntop(substr($packed, 12, 4));

        return $v4 === false ? null : $v4;
    }

    /**
     * @param  array<int,string>  $cidrs
     */
    private function matchesAny(string $ip, array $cidrs): bool
    {
        foreach ($cidrs as $cidr) {
            if ($this->ipInCidr($ip, $cidr)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Binary CIDR containment for both IPv4 and IPv6, comparing the first $bits of the packed
     * addresses. Returns false if the families differ or either side is unparseable.
     */
    private function ipInCidr(string $ip, string $cidr): bool
    {
        [$subnet, $maskLen] = array_pad(explode('/', $cidr, 2), 2, null);
        if ($maskLen === null || ! ctype_digit((string) $maskLen)) {
            return false;
        }

        $ipPacked = @inet_pton($ip);
        $subnetPacked = @inet_pton($subnet);
        if ($ipPacked === false || $subnetPacked === false) {
            return false;
        }
        if (strlen($ipPacked) !== strlen($subnetPacked)) {
            return false; // different families
        }

        $bits = (int) $maskLen;
        $maxBits = strlen($ipPacked) * 8;
        if ($bits < 0 || $bits > $maxBits) {
            return false;
        }

        $fullBytes = intdiv($bits, 8);
        if ($fullBytes > 0 && strncmp($ipPacked, $subnetPacked, $fullBytes) !== 0) {
            return false;
        }

        $remainingBits = $bits % 8;
        if ($remainingBits === 0) {
            return true;
        }

        $mask = 0xFF << (8 - $remainingBits) & 0xFF;

        return (ord($ipPacked[$fullBytes]) & $mask) === (ord($subnetPacked[$fullBytes]) & $mask);
    }

    private function sameIp(string $a, string $b): bool
    {
        $pa = @inet_pton($a);
        $pb = @inet_pton($b);

        return $pa !== false && $pb !== false && $pa === $pb;
    }
}
