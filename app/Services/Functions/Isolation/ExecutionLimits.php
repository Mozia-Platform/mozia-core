<?php

namespace App\Services\Functions\Isolation;

/** Hard resource bounds enforced by the sandbox for a single execution. */
final readonly class ExecutionLimits
{
    public function __construct(
        public int $timeoutMs,
        public int $memoryMb,
        public int $maxOutputBytes,
        public int $pids = 64,
    ) {}
}
