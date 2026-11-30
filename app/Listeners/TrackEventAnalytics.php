<?php

namespace App\Listeners;

use App\Events\MoziaEvent;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Log;
use Modules\Analytics\app\Services\AnalyticsService;
use Throwable;

class TrackEventAnalytics implements ShouldQueue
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
            $this->analyticsService->track($event->app, [
                'event' => "platform.{$eventName}",
                'payload' => $this->extractPayload($event),
            ]);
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
