<?php

namespace App\Services\Functions\Isolation;

/** Whether an isolation provider is usable right now, with a human-readable detail. */
final readonly class ProviderHealth
{
    public function __construct(
        public bool $ok,
        public string $detail = '',
    ) {}

    public static function ok(string $detail = 'ready'): self
    {
        return new self(true, $detail);
    }

    public static function unavailable(string $detail): self
    {
        return new self(false, $detail);
    }
}
