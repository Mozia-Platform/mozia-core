<?php

namespace Database\Factories;

use App\Enums\LifecycleHookEvent;
use App\Models\LifecycleHook;
use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Apps\app\Models\App;

/** @extends Factory<LifecycleHook> */
class LifecycleHookFactory extends Factory
{
    protected $model = LifecycleHook::class;

    public function definition(): array
    {
        return [
            'app_id' => App::factory(),
            'collection_id' => null,
            'event' => LifecycleHookEvent::BeforeCreate->value,
            'phase' => 'before',
            'url' => 'https://'.fake()->unique()->domainName().'/hook',
            'signing_secret' => ['secret' => bin2hex(random_bytes(32))],
            'secret_version' => 1,
            'active' => true,
            'priority' => 0,
            'timeout_ms' => null,
            'transform_allowed' => false,
            'description' => null,
            'created_by_type' => 'user',
            'created_by_id' => (string) fake()->numberBetween(1, 1000),
        ];
    }

    public function event(LifecycleHookEvent|string $event): static
    {
        $value = $event instanceof LifecycleHookEvent ? $event->value : $event;

        return $this->state(fn (): array => ['event' => $value]);
    }

    public function transforming(): static
    {
        return $this->state(fn (): array => ['transform_allowed' => true]);
    }

    public function inactive(): static
    {
        return $this->state(fn (): array => ['active' => false]);
    }
}
