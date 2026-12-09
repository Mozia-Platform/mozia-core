<?php

namespace Database\Factories;

use App\Enums\WebhookEventType;
use App\Models\WebhookSubscription;
use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Apps\app\Models\App;

/**
 * @extends Factory<WebhookSubscription>
 */
class WebhookSubscriptionFactory extends Factory
{
    protected $model = WebhookSubscription::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'app_id' => App::factory(),
            'name' => fake()->unique()->words(2, true),
            'url' => 'https://'.fake()->unique()->domainName().'/webhooks',
            'events' => [WebhookEventType::RecordCreated->value],
            'collection_id' => null,
            'enabled' => true,
            'signing_secret' => bin2hex(random_bytes(32)),
            'secret_version' => 1,
            'created_by_type' => 'user',
            'created_by_id' => (string) fake()->numberBetween(1, 1000),
        ];
    }

    /** @param list<string|WebhookEventType> $events */
    public function events(array $events): static
    {
        return $this->state(fn (): array => [
            'events' => array_map(
                static fn ($e): string => $e instanceof WebhookEventType ? $e->value : (string) $e,
                $events,
            ),
        ]);
    }

    public function disabled(): static
    {
        return $this->state(fn (): array => ['enabled' => false]);
    }

    public function forCollection(int $collectionId): static
    {
        return $this->state(fn (): array => ['collection_id' => $collectionId]);
    }
}
