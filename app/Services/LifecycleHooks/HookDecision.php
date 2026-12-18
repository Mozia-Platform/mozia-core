<?php

namespace App\Services\LifecycleHooks;

/**
 * The outcome of one before-hook invocation. `outcome` is one of allowed|transformed|rejected|
 * failed|timeout. `data` is the transformed write payload (transformed only). `reason` is the short
 * non-sensitive explanation (rejections and failures).
 */
final class HookDecision
{
    /** @param array<string,mixed>|null $data */
    private function __construct(
        public readonly string $outcome,
        public readonly ?array $data = null,
        public readonly ?string $reason = null,
    ) {}

    public static function allowed(): self
    {
        return new self('allowed');
    }

    /** @param array<string,mixed> $data */
    public static function transformed(array $data): self
    {
        return new self('transformed', $data);
    }

    public static function rejected(?string $reason): self
    {
        return new self('rejected', null, $reason);
    }

    public static function failed(string $reason, bool $timeout = false): self
    {
        return new self($timeout ? 'timeout' : 'failed', null, $reason);
    }
}
