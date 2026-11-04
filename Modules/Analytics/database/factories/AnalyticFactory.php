<?php

namespace Modules\Analytics\database\factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Analytics\app\Models\Analytic;
use Modules\Apps\app\Models\App;

/**
 * @extends Factory<Analytic>
 */
class AnalyticFactory extends Factory
{
    protected $model = Analytic::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'app_id' => App::factory(),
            'event' => fake()->randomElement(['page_view', 'api_call', 'login', 'signup', 'error']),
            'payload' => [
                'ip' => fake()->ipv4(),
                'user_agent' => fake()->userAgent(),
            ],
        ];
    }
}
