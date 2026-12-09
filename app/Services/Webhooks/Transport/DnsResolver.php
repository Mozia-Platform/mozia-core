<?php

namespace App\Services\Webhooks\Transport;

/**
 * Resolves a hostname to the full set of IP addresses it would connect to (A + AAAA). The SSRF
 * transport validates EVERY returned address and then pins the connection to a validated one, so
 * this resolver is the single source of truth for "where would a connection to this host go".
 *
 * It is an interface so tests can feed controlled address sets (public, private, mixed/rebinding)
 * without touching real DNS, and so an operator can later swap in a caching or DoH resolver.
 */
interface DnsResolver
{
    /**
     * Resolve a host to its IP addresses. A literal IP is returned as-is. The result is the
     * COMPLETE set the client could connect to; an empty array means "no address / unresolvable"
     * and the caller MUST treat that as a rejection (fail closed).
     *
     * @return array<int,string> IPv4 and IPv6 address strings (may be empty)
     */
    public function resolve(string $host): array;
}
