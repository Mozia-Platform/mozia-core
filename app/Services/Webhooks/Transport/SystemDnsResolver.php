<?php

namespace App\Services\Webhooks\Transport;

/**
 * Default DnsResolver backed by the system resolver. A literal IP is returned unchanged (so the
 * policy still validates it); a hostname is resolved to every A and AAAA record. Resolution
 * failures and empty results return [] so the caller fails closed.
 */
final class SystemDnsResolver implements DnsResolver
{
    public function resolve(string $host): array
    {
        $host = trim($host);
        if ($host === '') {
            return [];
        }

        // A bracketed or bare IP literal resolves to itself; the policy still vets it.
        $literal = trim($host, '[]');
        if (filter_var($literal, FILTER_VALIDATE_IP) !== false) {
            return [$literal];
        }

        $addresses = [];

        // IPv4 (A) records.
        $a = @gethostbynamel($host);
        if (is_array($a)) {
            foreach ($a as $ip) {
                $addresses[] = $ip;
            }
        }

        // IPv6 (AAAA) records, plus any A records dns_get_record also returns.
        $records = @dns_get_record($host, DNS_AAAA | DNS_A);
        if (is_array($records)) {
            foreach ($records as $record) {
                if (isset($record['ipv6']) && $record['ipv6'] !== '') {
                    $addresses[] = $record['ipv6'];
                }
                if (isset($record['ip']) && $record['ip'] !== '') {
                    $addresses[] = $record['ip'];
                }
            }
        }

        // De-duplicate while preserving order; the caller validates ALL of them anyway.
        return array_values(array_unique($addresses));
    }
}
