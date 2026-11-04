<?php

namespace Modules\Collections\app\Repositories;

use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;

class CollectionRepository
{
    /**
     * Get paginated collections for a given app.
     *
     * @return array{items: \Illuminate\Database\Eloquent\Collection, total: int}
     */
    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, Collection>
     */
    public function allForApp(App $app): \Illuminate\Database\Eloquent\Collection
    {
        return Collection::query()
            ->where('app_id', $app->id)
            ->withCount('records')
            ->latest()
            ->get();
    }

    public function paginateForApp(App $app, int $limit = 20, int $skip = 0): array
    {
        $query = Collection::query()
            ->where('app_id', $app->id);

        $total = $query->count();

        $items = (clone $query)
            ->withCount('records')
            ->latest()
            ->skip($skip)
            ->take($limit)
            ->get();

        return ['items' => $items, 'total' => $total];
    }

    /**
     * Create a new collection.
     *
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): Collection
    {
        return Collection::query()->create($data);
    }

    /**
     * Find a collection by ID within an app.
     */
    public function findForApp(App $app, int $collectionId): ?Collection
    {
        return Collection::query()
            ->where('app_id', $app->id)
            ->where('id', $collectionId)
            ->first();
    }

    /**
     * Update a collection.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(Collection $collection, array $data): Collection
    {
        $collection->update($data);

        return $collection->fresh();
    }

    /**
     * Delete a collection.
     */
    public function delete(Collection $collection): bool
    {
        return $collection->delete();
    }
}
