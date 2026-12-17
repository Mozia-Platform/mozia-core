<?php

namespace App\Services\LifecycleHooks;

use App\Enums\LifecycleHookEvent;
use App\Enums\LifecycleHookPhase;
use App\Jobs\SendLifecycleHookDeliveryJob;
use App\Models\LifecycleHook;
use App\Models\LifecycleHookDelivery;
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

        $ids = [];
        foreach ($hooks as $hook) {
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
}
