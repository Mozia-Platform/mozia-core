<?php

namespace Modules\Apps\database\factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;

/**
 * @extends Factory<AppSession>
 */
class AppSessionFactory extends Factory
{
    protected $model = AppSession::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $rawToken = 'mz_session_'.bin2hex(random_bytes(32));

        return [
            'app_id' => App::factory(),
            'app_user_id' => AppUser::factory(),
            'token_hash' => AppSession::hashToken($rawToken),
            'device_info' => [
                'device_name' => fake()->randomElement(['iPhone 15', 'Pixel 8', 'MacBook Pro', 'Galaxy S24']),
                'os' => fake()->randomElement(['iOS 17', 'Android 14', 'macOS 14', 'Windows 11']),
                'browser' => fake()->randomElement(['Safari', 'Chrome', 'Firefox', null]),
            ],
            'ip_address' => fake()->ipv4(),
            'last_active_at' => now(),
            'expires_at' => now()->addDays(30),
        ];
    }

    /**
     * Create an expired session.
     */
    public function expired(): static
    {
        return $this->state(fn () => [
            'expires_at' => now()->subDay(),
        ]);
    }

    /**
     * Create a session with no expiration.
     */
    public function permanent(): static
    {
        return $this->state(fn () => [
            'expires_at' => null,
        ]);
    }
}
