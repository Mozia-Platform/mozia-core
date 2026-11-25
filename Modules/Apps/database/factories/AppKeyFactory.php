<?php

namespace Modules\Apps\database\factories;

use App\Enums\AppKeyType;
use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;

/**
 * Keys are made the way the application issues them: only the hash and the hint are
 * stored, and the raw value is available on the model's transient `$rawKey` -- which is
 * what tests send in X-Mozia-App-Key. `legacyPlaintext()` makes a key as it was stored
 * before API keys P0 (plaintext kept alongside the hash).
 *
 * @extends Factory<AppKey>
 */
class AppKeyFactory extends Factory
{
    protected $model = AppKey::class;

    /** Marker attribute for legacyPlaintext(); removed before the model is saved. */
    private const LEGACY = '__legacy_plaintext';

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $type = fake()->randomElement(AppKeyType::cases());

        return [
            'app_id' => App::factory(),
            'key_type' => $type,
            // The raw value; moved to $rawKey (and dropped from storage) in configure().
            'key_value' => AppKey::generateKeyValue($type),
            'scopes' => null,
            'expires_at' => null,
            'is_revoked' => false,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (AppKey $key): void {
            $raw = (string) $key->getAttribute('key_value');
            $legacy = $key->getAttribute(self::LEGACY) === true;
            $key->offsetUnset(self::LEGACY);

            $key->rawKey = $raw;
            $key->key_hash = AppKey::hashKeyValue($raw);
            $key->key_hint = AppKey::hintFor($raw);
            $key->key_value = $legacy ? $raw : null;
        });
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
     * A key as stored before API keys P0: plaintext value kept next to the hash.
     */
    public function legacyPlaintext(): static
    {
        return $this->state(fn () => [self::LEGACY => true]);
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
