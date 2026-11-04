<?php

namespace Modules\Collections\database\factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;

/**
 * @extends Factory<Collection>
 */
class CollectionFactory extends Factory
{
    protected $model = Collection::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'app_id' => App::factory(),
            'name' => fake()->unique()->word(),
            'schema' => [
                'fields' => [
                    ['name' => 'title', 'type' => 'string', 'required' => true],
                    ['name' => 'content', 'type' => 'text', 'required' => false],
                ],
            ],
        ];
    }
}
