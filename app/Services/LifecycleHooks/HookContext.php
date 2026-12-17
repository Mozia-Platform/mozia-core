<?php

namespace App\Services\LifecycleHooks;

use Illuminate\Support\Str;

/**
 * Per-write context carried through the lifecycle hook engine. `depth` drives recursion protection:
 * a record write initiated by a hook endpoint (which echoes the Mozia-Hook-Depth header) increments
 * it, and before-hooks are blocked once it reaches the configured maximum. `correlationId` ties the
 * before and after executions of one write together in history. `actor` is a compact, non-sensitive
 * descriptor of who made the write (never a token/secret).
 */
final class HookContext
{
    /** @param array{type?:string,id?:string|int|null} $actor */
    public function __construct(
        public readonly string $correlationId,
        public readonly int $depth = 0,
        public readonly array $actor = [],
    ) {}

    public static function fresh(array $actor = [], int $depth = 0): self
    {
        return new self(Str::uuid()->toString(), max(0, $depth), $actor);
    }
}
