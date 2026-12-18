<?php

namespace App\Services\Functions\Isolation;

/** The bounded, secret-redacted outcome of a sandbox execution. Providers return this for ordinary
 *  function outcomes (success/crash/timeout/oom); they only throw for internal provider faults. */
final readonly class ExecutionResult
{
    public const SUCCEEDED = 'succeeded';

    public const FAILED = 'failed';

    public const TIMEOUT = 'timeout';

    public const OOM = 'oom';

    public const REJECTED = 'rejected';

    public const ISOLATION_ERROR = 'isolation_error';

    public function __construct(
        public string $status,
        public ?int $exitCode,
        public mixed $result,
        public string $logs,
        public int $durationMs,
        public bool $truncated = false,
        public ?string $errorCode = null,
        public ?string $errorMessage = null,
    ) {}

    public function isTerminalSuccess(): bool
    {
        return $this->status === self::SUCCEEDED;
    }

    /** Only an internal isolation fault is worth retrying; function crashes/timeouts are terminal. */
    public function isRetryable(): bool
    {
        return $this->status === self::ISOLATION_ERROR;
    }
}
