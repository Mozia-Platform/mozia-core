<?php

namespace Modules\Apps\database\factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\Installation;

/**
 * @extends Factory<Installation>
 */
class InstallationFactory extends Factory
{
    protected $model = Installation::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'app_id' => App::factory(),
            'device_token' => Str::random(64),
            'device_type' => fake()->randomElement(['ios', 'android', 'web', 'desktop']),
            'app_user_id' => null,
            'app_version' => fake()->semver(),
            'locale' => fake()->randomElement(['en', 'es', 'fr', 'de', 'ja']),
            'push_type' => fake()->randomElement(['fcm', 'apns', null]),
        ];
    }

    /**
     * Link the installation to an app user.
     */
    public function forAppUser(\Modules\Apps\app\Models\AppUser $appUser): static
    {
        return $this->state(fn () => [
            'app_user_id' => $appUser->id,
        ]);
    }

    /**
     * Create an iOS installation.
     */
    public function ios(): static
    {
        return $this->state(fn () => [
            'device_type' => 'ios',
            'push_type' => 'apns',
        ]);
    }

    /**
     * Create an Android installation.
     */
    public function android(): static
    {
        return $this->state(fn () => [
            'device_type' => 'android',
            'push_type' => 'fcm',
        ]);
    }
}
