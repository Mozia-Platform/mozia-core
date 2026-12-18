<?php

namespace App\Services\LifecycleHooks;

use App\Enums\LifecycleHookEvent;
use App\Enums\LifecycleHookPhase;
use App\Jobs\SendLifecycleHookDeliveryJob;
use App\Models\LifecycleHook;
use App\Models\LifecycleHookDelivery;
use App\Models\MoziaFunction;
use App\Services\Functions\FunctionInvocationDispatcher;
use Illuminate\Support\Facades\DB;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;

/**
 * Enqueues durable AFTER lifecycle hook deliveries. Called by RecordService INSIDE the write
 * transaction, so a rolled-back write leaves no delivery row and fires no after-hook (atomicity). One
 * row per matching active hook; the destination URL and payload are snapshotted at enqueue. Workers
 * are dispatched only after the transaction commits (DB::afterCommit); the scheduled reconciler is the
 * reliability backstop if the immediate dispatch is lost.
 */
class AfterHookDispatcher
{
    // NOTE: FunctionInvocationDispatcher is resolved LAZILY (app()) in the function-target branch, not
    // constructor-injected — RecordService depends on this dispatcher and the function invoker depends
    // (transitively) on RecordService, so eager injection would be a container resolution cycle.

    public function available(): bool
    {
        return (bool) config('mozia.lifecycle_hooks.available', true);
    }

    /**
     * @param  array<string,mixed>  $recordData  the committed record data (snapshot)
     */
    public function enqueue(
        App $app,
        ?Collection $collection,
        string $operation,
        ?string $recordId,
        array $recordData,
        HookContext $ctx,
    ): void {
        if (! $this->available()) {
            return;
        }

        $events = array_map(
            static fn (LifecycleHookEvent $e): string => $e->value,
            LifecycleHookEvent::forOperation($operation, LifecycleHookPhase::After),
        );
        if ($events === []) {
            return;
        }

        $hooks = LifecycleHook::query()
            ->activeFor($app->id, $collection?->id, $events)
            ->get();
        if ($hooks->isEmpty()) {
            return;
        }

        $maxAttempts = (int) config('mozia.lifecycle_hooks.after.max_attempts', 8);
        $appRef = (string) ($app->slug ?? $app->id);
        $collRef = $collection !== null ? (string) ($collection->name ?? $collection->id) : null;

        // A function-target hook (Core 1.6.0 M4) enqueues an ASYNC function invocation instead of an
        // HTTP delivery, decoupled from the write transaction (DB::afterCommit), carrying depth+1 so a
        // function→write→hook→function loop is bounded by functions.max_depth. Never public; the
        // function runs out-of-process under the fail-closed isolation gate.
        $maxDepth = (int) config('mozia.functions.max_depth', 3);
        $childDepth = (int) $ctx->depth + 1;
        $functionHooks = $hooks->filter(fn (LifecycleHook $h): bool => $h->isFunctionTarget());
        if ($functionHooks->isNotEmpty() && $childDepth < $maxDepth && config('mozia.functions.available', false)) {
            $this->enqueueFunctionTargets($functionHooks, $app, $collection, $operation, $recordId, $recordData, $ctx, $childDepth);
        }

        $ids = [];
        foreach ($hooks as $hook) {
            if ($hook->isFunctionTarget()) {
                continue; // handled above (no HTTP delivery row)
            }
            // Stable body WITHOUT a timestamp — the worker stamps and signs at send time so the
            // signature covers the exact bytes it transmits.
            $body = LifecycleHookRequest::body(
                $appRef, $collRef, $hook->event, 'after',
                null, $recordId, $recordData, $ctx->actor, $ctx->correlationId, 0,
            );
            unset($body['timestamp']);

            $delivery = LifecycleHookDelivery::create([
                'hook_id' => $hook->id,
                'app_id' => $app->id,
                'event' => $hook->event,
                'target_url' => $hook->url,
                'record_id' => $recordId,
                'payload' => json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'correlation_id' => $ctx->correlationId,
                'status' => LifecycleHookDelivery::STATUS_QUEUED,
                'attempts' => 0,
                'next_attempt_at' => now(),
            ]);
            $ids[] = $delivery->id;
        }

        // Dispatch only after the record transaction commits. If this process dies before dispatch,
        // the scheduled reconciler picks the queued rows up.
        DB::afterCommit(function () use ($ids): void {
            foreach ($ids as $id) {
                SendLifecycleHookDeliveryJob::dispatch($id);
            }
        });
    }

    /**
     * Enqueue an async function invocation per function-target hook (Core 1.6.0 M4). dispatchAsync
     * inserts a queued invocation inside this transaction and dispatches the worker on commit (the same
     * transactional-outbox pattern as URL deliveries), so a rolled-back write triggers no function.
     *
     * @param  \Illuminate\Support\Collection<int,LifecycleHook>  $hooks
     * @param  array<string,mixed>  $recordData
     */
    private function enqueueFunctionTargets(
        \Illuminate\Support\Collection $hooks,
        App $app,
        ?Collection $collection,
        string $operation,
        ?string $recordId,
        array $recordData,
        HookContext $ctx,
        int $childDepth,
    ): void {
        $input = [
            'event' => null,            // set per hook below
            'operation' => $operation,
            'collection' => $collection !== null ? (string) ($collection->name ?? $collection->id) : null,
            'record_id' => $recordId,
            'record' => $recordData,
            'correlation_id' => $ctx->correlationId,
            'actor' => $ctx->actor,
        ];

        // Bound fan-out WIDTH per write; combined with max_depth this bounds the whole async chain.
        $maxFanout = (int) config('mozia.functions.max_lifecycle_fanout', 10);
        $hooks = $hooks->take(max(1, $maxFanout));

        foreach ($hooks as $hook) {
            $function = MoziaFunction::query()
                ->whereKey($hook->target_function_id)
                ->where('app_id', $app->id)
                ->first();
            if ($function === null || ! $function->active) {
                continue; // nothing to run (don't create a doomed invocation)
            }

            app(FunctionInvocationDispatcher::class)->dispatchAsync($function, ['event' => $hook->event] + $input, [
                'trigger' => 'lifecycle_hook',
                'caller_type' => 'lifecycle_hook',
                'caller_id' => (string) $hook->id,
                'depth' => $childDepth,
            ]);
        }
    }
}
