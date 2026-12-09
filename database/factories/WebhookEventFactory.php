<?php

namespace Database\Factories;

use App\Enums\WebhookEventType;
use App\Models\WebhookEvent;
use App\Services\Webhooks\WebhookEventEnvelope;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Modules\Apps\app\Models\App;

/**
 * @extends Factory<WebhookEvent>
 */
class WebhookEventFactory extends Factory
{
    protected $model = WebhookEvent::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'event_id' => (string) Str::ulid(),
            'app_id' => App::factory(),
            'type' => WebhookEventType::RecordCreated->value,
            'schema_version' => WebhookEventEnvelope::SCHEMA_VERSION,
            'resource_type' => 'record',
            'resource_id' => (string) fake()->numberBetween(1, 10000),
            'collection_id' => null,
            'occurred_at' => now(),
            'payload' => [],
            'dispatched_at' => null,
            'claimed_at' => null,
            'claimed_by' => null,
        ];
    }

    public function type(WebhookEventType|string $type): static
    {
        return $this->state(fn (): array => [
            'type' => $type instanceof WebhookEventType ? $type->value : $type,
        ]);
    }

    public function forCollection(?int $collectionId): static
    {
        return $this->state(fn (): array => ['collection_id' => $collectionId]);
    }

    public function dispatched(): static
    {
        return $this->state(fn (): array => ['dispatched_at' => now()]);
    }
}
