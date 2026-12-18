<?php

namespace App\Services\Functions\Isolation;

/** Default-deny network policy. `allowHosts` is a short allowlist (normally just the Core API host)
 *  used only when a function declares it needs scoped Mozia access. */
final readonly class NetworkPolicy
{
    /** @param array<int, string> $allowHosts */
    public function __construct(
        public bool $denyAll = true,
        public array $allowHosts = [],
    ) {}

    public static function denyAll(): self
    {
        return new self(true, []);
    }
}
