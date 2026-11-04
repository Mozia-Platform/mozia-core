<?php

namespace Modules\Files\database\factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Apps\app\Models\App;
use Modules\Files\app\Models\File;

/**
 * @extends Factory<File>
 */
class FileFactory extends Factory
{
    protected $model = File::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'app_id' => App::factory(),
            'app_user_id' => null,
            'filename' => fake()->word().'.txt',
            'path' => fn (array $attributes): string => 'apps/'.$attributes['app_id'].'/'.fake()->uuid().'.txt',
            'disk' => 'local',
            'mime_type' => 'text/plain',
            'size' => fake()->numberBetween(100, 10000),
            'acl' => null,
        ];
    }
}
