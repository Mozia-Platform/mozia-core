<?php

namespace Modules\Apps\app\Services;

use App\Events\AppCreated;
use App\Models\User;
use Illuminate\Support\Str;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Repositories\AppRepository;

class AppService
{
    public function __construct(
        protected AppRepository $repository,
    ) {}

    /**
     * Get paginated apps for a user.
     *
     * @return array{items: \Illuminate\Database\Eloquent\Collection, total: int}
     */
    public function listForUser(User $user, int $limit = 20, int $skip = 0): array
    {
        return $this->repository->paginateForUser($user, $limit, $skip);
    }

    /**
     * Create a new app for the given user.
     *
     * @param  array{name: string, description?: string}  $data
     */
    public function create(User $user, array $data): App
    {
        $app = $this->repository->create([
            'name' => $data['name'],
            'slug' => Str::slug($data['name']),
            'owner_id' => $user->id,
            'description' => $data['description'] ?? null,
        ]);

        // Default roles are auto-seeded via App::booted() event

        $this->repository->addUser($app, $user, 'admin');

        event(new AppCreated($app));

        return $app;
    }

    /**
     * Update an existing app.
     *
     * @param  array{name?: string, description?: string}  $data
     */
    public function update(App $app, array $data): App
    {
        $updateData = [];

        if (isset($data['name'])) {
            $updateData['name'] = $data['name'];
            $updateData['slug'] = Str::slug($data['name']);
        }

        if (array_key_exists('description', $data)) {
            $updateData['description'] = $data['description'];
        }

        return $this->repository->update($app, $updateData);
    }

    /**
     * Delete an app.
     */
    public function delete(App $app): bool
    {
        return $this->repository->delete($app);
    }

    /**
     * Add a member to the app.
     */
    public function addMember(App $app, User $user, string $role = 'viewer'): void
    {
        $this->repository->addUser($app, $user, $role);
    }
}
