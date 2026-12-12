<?php

namespace Database\Factories;

use App\Models\WebhookDelivery;
use App\Models\WebhookEvent;
use App\Models\WebhookSubscription;
use App\Services\Webhooks\WebhookDeliveryStatus;
use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Apps\app\Models\App;

/**
 * @extends Factory<WebhookDelivery>
 */
class WebhookDeliveryFactory extends Factory
{
    protected $model = WebhookDelivery::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $event = WebhookEvent::factory();

        return [
            'webhook_event_id' => $event,
            'subscription_id' => WebhookSubscription::factory(),
            'app_id' => App::factory(),
            'event_id' => (string) \Illuminate\Support\Str::ulid(),
            'status' => WebhookDeliveryStatus::Queued->value,
            'attempts' => 0,
            'next_attempt_at' => now(),
            'claimed_at' => null,
            'claimed_by' => null,
            'last_attempt_at' => null,
            'last_status_code' => null,
            'last_error_code' => null,
            'response_summary' => null,
            'delivered_at' => null,
        ];
    }

    public function status(WebhookDeliveryStatus|string $status): static
    {
        return $this->state(fn (): array => [
            'status' => $status instanceof WebhookDeliveryStatus ? $status->value : $status,
        ]);
    }

    /** A Processing row whose claim is $seconds old (abandoned when past the stale window). */
    public function staleClaimed(int $seconds = 600): static
    {
        return $this->state(fn (): array => [
            'status' => WebhookDeliveryStatus::Processing->value,
            'claimed_at' => now()->subSeconds($seconds),
            'claimed_by' => 'dead-worker',
        ]);
    }
}
