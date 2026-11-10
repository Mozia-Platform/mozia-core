<?php

namespace Modules\Apps\app\Repositories;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Modules\Apps\app\Models\App;

class AppRepository
{
    /**
     * Get paginated apps accessible by the given user.
     * Super admins can see all apps.
     *
     * @return array{items: \Illuminate\Database\Eloquent\Collection, total: int}
     */
    public function paginateForUser(User $user, int $limit = 20, int $skip = 0): array
    {
        $query = $this->queryForUser($user);

        $total = $query->count();

        $items = (clone $query)
            ->with('owner')
            ->latest()
            ->skip($skip)
            ->take($limit)
            ->get();

        return ['items' => $items, 'total' => $total];
    }

    /**
     * Build the base query for apps visible to a user.
     */
    protected function queryForUser(User $user): Builder
    {
        if ($user->isSuperAdmin()) {
            return App::query();
        }

        return App::query()
            ->where('owner_id', $user->id)
            ->orWhereHas('users', fn ($query) => $query->where('user_id', $user->id));
    }

    /**
     * Create a new app.
     *
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): App
    {
        return App::query()->create($data);
    }

    /**
     * Find an app by ID.
     */
    public function find(int $id): ?App
    {
        return App::query()->find($id);
    }

    /**
     * Update an app.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(App $app, array $data): App
    {
        $app->update($data);

        return $app->fresh();
    }

    /**
     * Delete an app.
     */
    public function delete(App $app): bool
    {
        return $app->delete();
    }

    /**
     * Add a user to an app with a specific role.
     */
    public function addUser(App $app, User $user, string $role = 'viewer'): void
    {
        $app->users()->syncWithoutDetaching([
            $user->id => ['role' => $role],
        ]);

        $app->flushPermissionCache();
    }
}
