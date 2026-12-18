<?php

namespace App\Jobs;

use App\Services\Functions\FunctionRunner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Executes one function_invocation (Core 1.6.0), post-commit, at-least-once. Carries ONLY the
 * invocation id; the function, revision, env and secrets are resolved and decrypted inside the worker
 * (never in the queue payload or any log). The actual claim-fencing, out-of-process execution via the
 * isolation provider, and bounded/redacted result recording live in FunctionRunner.
 *
 * NOTE: the retry schedule is driven by FunctionRunner through next_attempt_at + the reconciler; this
 * job does not define `backoff()` (reserved by Illuminate\Queue\Queue — a private backoff() fatals the
 * database/redis queue, as learned in 1.5.0).
 */
class RunFunctionInvocationJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1; // one claim per dispatch; retries are re-dispatched by the reconciler

    public function __construct(public int $invocationId) {}

    public function handle(FunctionRunner $runner): void
    {
        $runner->run($this->invocationId);
    }
}
