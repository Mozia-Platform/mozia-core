<?php

namespace Modules\Apps\database\factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppUser;

class AppUserFactory extends Factory
{
    protected $model = AppUser::class;

    public function definition(): array
    {
        return [
            'app_id' => App::factory(),
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'password' => 'password',
            'email_verified_at' => now(),
        ];
    }

    public function unverified(): static
    {
        return $this->state(fn () => ['email_verified_at' => null]);
    }
}
