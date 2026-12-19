<?php

namespace App\Console\Commands;

use App\Enums\FunctionInvocationStatus;
use App\Jobs\RunFunctionInvocationJob;
use App\Models\FunctionInvocation;
use Illuminate\Console\Command;

/**
 * Core 1.6.0 Functions Runtime: durable reconciler for async invocations, mirroring the lifecycle/
 * webhook dispatchers. Re-dispatches invocations that are due (queued past next_attempt_at) or
 * abandoned (processing with a stale claim — e.g. a worker crashed mid-execution). The job's own atomic
 * fenced claim is the mutual exclusion, so a duplicate dispatch is a harmless no-op. At-least-once:
 * this is how a crash between claim and record is recovered. Portable across PG/MySQL/MariaDB.
 */
class FunctionInvokeDispatchCommand extends Command
{
    protected $signature = 'mozia:function-invoke-dispatch {--limit=500 : Max rows per run} {--stale=300 : Seconds after which an in-flight claim is abandoned}';

    protected $description = 'Re-dispatch due/abandoned function invocations (reconciler).';

    public function handle(): int
    {
        if (! config('mozia.functions.available')) {
            $this->info('Functions runtime unavailable; nothing to dispatch.');

            return self::SUCCESS;
        }

        $limit = (int) $this->option('limit');
        // Never abandon an in-flight claim sooner than a function could still be legitimately running
        // (derives from max_timeout_ms), so a slow invocation is not re-dispatched into a double run.
        $stale = max((int) $this->option('stale'), \App\Services\Functions\FunctionRunner::reclaimFloorSeconds());
        $staleBefore = now()->subSeconds($stale);

        $ids = FunctionInvocation::query()
            ->where('mode', 'async')
            ->where(function ($q) use ($staleBefore): void {
                $q->where(function ($due): void {
                    $due->where('status', FunctionInvocationStatus::Queued->value)
                        ->where(function ($t): void {
                            $t->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now());
                        });
                })->orWhere(function ($stale) use ($staleBefore): void {
                    $stale->where('status', FunctionInvocationStatus::Processing->value)
                        ->whereNotNull('claimed_at')
                        ->where('claimed_at', '<=', $staleBefore);
                });
            })
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');

        $ids->each(fn ($id) => RunFunctionInvocationJob::dispatch((int) $id));

        $this->info("Re-dispatched {$ids->count()} due function invocation(s).");

        return self::SUCCESS;
    }
}
