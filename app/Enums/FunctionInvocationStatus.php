<?php

namespace App\Enums;

/** Lifecycle of a function_invocations row. Terminal = anything except queued/processing. */
enum FunctionInvocationStatus: string
{
    case Queued = 'queued';
    case Processing = 'processing';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Timeout = 'timeout';
    case Oom = 'oom';
    case Cancelled = 'cancelled';
    case Rejected = 'rejected';

    public function isTerminal(): bool
    {
        return ! in_array($this, [self::Queued, self::Processing], true);
    }

    public function isSuccess(): bool
    {
        return $this === self::Succeeded;
    }
}
