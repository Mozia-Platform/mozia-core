<?php

namespace App\Services\Functions;

use App\Enums\FunctionInvocationStatus;
use App\Jobs\RunFunctionInvocationJob;
use App\Models\FunctionInvocation;
use App\Models\MoziaFunction;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Creates and dispatches function invocations (Core 1.6.0). An async invocation inserts a queued row
 * (inside any surrounding transaction — transactional outbox) and dispatches the worker on commit; the
 * minutely reconciler re-dispatches due/abandoned rows. A sync invocation inserts the row and runs it
 * inline through the same FunctionRunner (still out-of-process via the provider), returning the fresh
 * row. Recursion depth is carried through so fn→invoke→fn chains are bounded.
 */
final class FunctionInvocationDispatcher
{
    public function __construct(
        private readonly FunctionRunner $runner,
        private readonly Config $config,
    ) {}

    /** @param array{trigger?:string,caller_type?:?string,caller_id?:?string,depth?:int} $meta */
    public function dispatchAsync(MoziaFunction $function, mixed $input, array $meta = []): FunctionInvocation
    {
        $invocation = $this->create($function, $input, 'async', $meta);

        DB::afterCommit(function () use ($invocation): void {
            RunFunctionInvocationJob::dispatch($invocation->id);
        });

        return $invocation;
    }

    /** Runs synchronously inline (bounded by the provider timeout) and returns the recorded row. */
    public function dispatchSync(MoziaFunction $function, mixed $input, array $meta = []): FunctionInvocation
    {
        $invocation = $this->create($function, $input, 'sync', $meta);
        $this->runner->run($invocation->id);

        return $invocation->fresh() ?? $invocation;
    }

    private function create(MoziaFunction $function, mixed $input, string $mode, array $meta): FunctionInvocation
    {
        $cap = (int) $this->config->get('mozia.functions.max_output_bytes', 262144);
        $json = json_encode($input, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        $json = is_string($json) ? $json : 'null';
        if (strlen($json) > $cap) {
            $json = substr($json, 0, $cap);
        }

        return FunctionInvocation::query()->create([
            'function_id' => $function->id,
            'revision_id' => $function->active_revision_id,
            'app_id' => $function->app_id,
            'correlation_id' => (string) Str::uuid(),
            'mode' => $mode,
            'trigger' => $meta['trigger'] ?? 'api',
            'caller_type' => $meta['caller_type'] ?? null,
            'caller_id' => $meta['caller_id'] ?? null,
            'depth' => (int) ($meta['depth'] ?? 0),
            'input' => $json,
            'status' => FunctionInvocationStatus::Queued->value,
            'attempts' => 0,
            'next_attempt_at' => Carbon::now(),
        ]);
    }
}
