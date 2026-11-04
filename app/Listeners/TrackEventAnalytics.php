<?php

namespace App\Listeners;

use App\Events\MoziaEvent;
use Illuminate\Contracts\Queue\ShouldQueue;
use Modules\Analytics\app\Services\AnalyticsService;

class TrackEventAnalytics implements ShouldQueue
{
    public function __construct(
        protected AnalyticsService $analyticsService,
    ) {}

    public function handle(MoziaEvent $event): void
    {
        $eventName = class_basename($event);
        $payload = $this->extractPayload($event);

        $this->analyticsService->track($event->app, [
            'event' => "platform.{$eventName}",
            'payload' => $payload,
        ]);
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
