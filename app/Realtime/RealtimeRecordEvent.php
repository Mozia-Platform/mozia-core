<?php

namespace App\Realtime;

use App\Support\Records\RecordJsonShape;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * REL-09B: ShouldBroadcastNow. This event is only ever raised from BroadcastRealtimeEventJob,
 * which is already queued on the realtime queue, so sending it then and there is the one
 * asynchronous hop. As a ShouldBroadcast it queued a second job per recipient on the default
 * queue: delivery then depended on a default-queue worker, and with the transport down each
 * one ended in failed_jobs.
 */
class RealtimeRecordEvent implements ShouldBroadcastNow
{
    use Dispatchable;
    use InteractsWithSockets;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        protected string $channel,
        public array $payload,
        public string $subscriptionId,
    ) {}

    /**
     * @return array<Channel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel($this->channel)];
    }

    public function broadcastAs(): string
    {
        return $this->payload['type'] ?? 'record.event';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        $payload = $this->payload;

        // Stage 2 G1: the record's `data` is a JSON object on the wire, as over REST. The
        // public payload stays a plain array for the job and its listeners.
        if (is_array($payload['record']['data'] ?? null)) {
            $payload['record']['data'] = RecordJsonShape::object($payload['record']['data']);
        }

        return [
            'subscription_id' => $this->subscriptionId,
            ...$payload,
        ];
    }
}
