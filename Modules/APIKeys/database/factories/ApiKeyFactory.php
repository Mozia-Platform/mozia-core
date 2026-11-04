<?php

namespace Modules\APIKeys\database\factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Modules\APIKeys\app\Models\ApiKey;
use Modules\Apps\app\Models\App;

/**
 * @extends Factory<ApiKey>
 */
class ApiKeyFactory extends Factory
{
    protected $model = ApiKey::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'app_id' => App::factory(),
            'key' => Str::random(64),
            'type' => fake()->randomElement(['read', 'write', 'admin']),
            'scopes' => null,
            'expires_at' => null,
        ];
    }

    /**
     * Set the key to expire at a specific date.
     */
    public function expiresAt(\DateTimeInterface $date): static
    {
        return $this->state(fn (array $attributes) => [
            'expires_at' => $date,
        ]);
    }

    /**
     * Set granular scopes on the key.
     *
     * @param  array<string>  $scopes
     */
    public function withScopes(array $scopes): static
    {
        return $this->state(fn (array $attributes) => [
            'scopes' => $scopes,
        ]);
    }
}
