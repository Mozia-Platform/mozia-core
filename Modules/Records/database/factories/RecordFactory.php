<?php

namespace Modules\Records\database\factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

/**
 * @extends Factory<Record>
 */
class RecordFactory extends Factory
{
    protected $model = Record::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'app_id' => App::factory(),
            'collection_id' => Collection::factory(),
            'data' => [
                'title' => fake()->sentence(),
                'content' => fake()->paragraph(),
            ],
            'acl' => null,
        ];
    }

    /**
     * Set ACL with restricted read/write for specific users.
     *
     * @param  array<int>  $readUsers
     * @param  array<int>  $writeUsers
     */
    public function withAcl(array $readUsers = [], array $writeUsers = []): static
    {
        return $this->state(fn (array $attributes) => [
            'acl' => [
                'read' => ['app_users' => $readUsers, 'roles' => ['admin']],
                'write' => ['app_users' => $writeUsers, 'roles' => ['admin']],
            ],
        ]);
    }

    /**
     * Restrict a record to named dashboard members.
     *
     * Dashboard ids live in their own key: the legacy `users` key resolves to app
     * users only, so a dashboard grant written there would land on whichever app
     * user happens to share the number.
     */
    public function withDashboardAcl(array $readUsers = [], array $writeUsers = []): static
    {
        return $this->state(fn (array $attributes) => [
            'acl' => [
                'read' => ['dashboard_users' => $readUsers, 'roles' => ['admin']],
                'write' => ['dashboard_users' => $writeUsers, 'roles' => ['admin']],
            ],
        ]);
    }
}
