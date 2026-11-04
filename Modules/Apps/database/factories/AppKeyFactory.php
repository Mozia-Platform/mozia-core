<?php

namespace Modules\Apps\database\factories;

use App\Enums\AppKeyType;
use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;

/**
 * @extends Factory<AppKey>
 */
class AppKeyFactory extends Factory
{
    protected $model = AppKey::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $type = fake()->randomElement(AppKeyType::cases());

        return [
            'app_id' => App::factory(),
            'key_type' => $type,
            'key_value' => AppKey::generateKeyValue($type),
            'scopes' => null,
            'expires_at' => null,
            'is_revoked' => false,
        ];
    }

    /**
     * Create a key of a specific type.
     */
    public function ofType(AppKeyType $type): static
    {
        return $this->state(fn () => [
            'key_type' => $type,
            'key_value' => AppKey::generateKeyValue($type),
        ]);
    }

    /**
     * Mark the key as revoked.
     */
    public function revoked(): static
    {
        return $this->state(fn () => [
            'is_revoked' => true,
        ]);
    }

    /**
     * Set the key to expire at a specific date.
     */
    public function expiresAt(\DateTimeInterface $date): static
    {
        return $this->state(fn () => [
            'expires_at' => $date,
        ]);
    }

    /**
     * Set scopes on the key.
     *
     * @param  array<string>  $scopes
     */
    public function withScopes(array $scopes): static
    {
        return $this->state(fn () => [
            'scopes' => $scopes,
        ]);
    }
}
