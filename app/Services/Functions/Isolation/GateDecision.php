<?php

namespace App\Services\Functions\Isolation;

/** The outcome of the fail-closed isolation gate: either an allowed provider, or a refusal reason. */
final readonly class GateDecision
{
    private function __construct(
        public bool $allowed,
        public ?IsolationProvider $provider,
        public ?string $reasonCode,
        public ?string $reason,
    ) {}

    public static function allow(IsolationProvider $provider): self
    {
        return new self(true, $provider, null, null);
    }

    public static function refuse(string $code, string $reason): self
    {
        return new self(false, null, $code, $reason);
    }
}
