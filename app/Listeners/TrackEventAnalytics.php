<?php

namespace App\Listeners;

use App\Events\MoziaEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Analytics\app\Services\AnalyticsService;
use Throwable;

/**
 * Records a `platform.*` analytics event for each write.
 *
 * It runs synchronously (not queued): a queued listener serialises the event and restores its
 * model when the job runs, which fails for a delete event whose model is already gone
 * (ModelNotFoundException) and, on the sync queue, surfaced out of the write that dispatched it.
 * Running inline uses the in-memory model, so deletes record correctly, and the handler below
 * isolates every analytics failure from the write and its transaction.
 */
class TrackEventAnalytics
{
    public function __construct(
        protected AnalyticsService $analyticsService,
    ) {}

    public function handle(MoziaEvent $event): void
    {
        // Respect the Analytics module's lifecycle: when it is disabled or not installed
        // there is nothing to record, and this costs no database query on the write path.
        if (! $this->analyticsService->isAvailable()) {
            return;
        }

        $eventName = class_basename($event);

        try {
            // Isolate the analytics write in its own savepoint when a transaction is open, so a
            // failure rolls back only this write and never aborts the caller's transaction
            // (notably on PostgreSQL, where a failed statement poisons the whole transaction).
            DB::transaction(fn () => $this->analyticsService->track($event->app, [
                'event' => "platform.{$eventName}",
                'payload' => $this->extractPayload($event),
            ]));
        } catch (Throwable $e) {
            // Analytics is best-effort and must never break the write that dispatched the
            // event, nor its transaction. Log the failure with identifiers and codes only —
            // never the exception message, query or bindings, which can carry record data.
            Log::warning('Analytics tracking skipped after a failure', [
                'event' => "platform.{$eventName}",
                'app_id' => $event->app->id ?? null,
                'exception' => $e::class,
                'code' => (string) $e->getCode(),
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function extractPayload(MoziaEvent $event): array
    {
        $payload = ['event_class' => get_class($event)];

        if (property_exists($event, 'record')) {
            $payload['record_id'] = $event->record->id;
        }
        if (property_exists($event, 'file')) {
            $payload['file_id'] = $event->file->id;
        }
        if (property_exists($event, 'collection')) {
            $payload['collection_id'] = $event->collection->id;
        }
        if (property_exists($event, 'appUser')) {
            $payload['app_user_id'] = $event->appUser->id;
        }

        return $payload;
    }
}
