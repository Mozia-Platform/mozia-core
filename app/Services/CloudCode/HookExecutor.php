<?php

namespace App\Services\CloudCode;

use App\Exceptions\CloudCode\CloudCodeDisabledException;
use App\Models\CloudHook;
use App\Support\AppContext;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;

/**
 * Executes cloud hooks (beforeSave, afterSave, beforeDelete, afterDelete)
 * for a given collection and event type.
 *
 * beforeSave hooks can modify data or throw to abort.
 * afterSave/afterDelete hooks are fire-and-forget.
 */
class HookExecutor
{
    /**
     * Run all active hooks of a given event type for a collection.
     *
     * For 'beforeSave', the hook may modify $data by returning an array.
     * For 'beforeDelete', throwing an exception aborts the delete.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed> Potentially modified data
     *
     * @throws CloudCodeException
     */
    public function execute(
        App $app,
        Collection $collection,
        string $eventType,
        array $data = [],
        ?AppContext $context = null,
    ): array {
        $hooks = CloudHook::query()
            ->where('app_id', $app->id)
            ->where('collection_id', $collection->id)
            ->where('event_type', $eventType)
            ->where('active', true)
            ->get();

        if ($hooks->isEmpty()) {
            return $data;
        }

        throw new CloudCodeDisabledException;
    }

    /**
     * Check if hooks exist for a given event on a collection.
     */
    public function hasHooks(int $appId, int $collectionId, string $eventType): bool
    {
        return $this->hasAnyHooks($appId, $collectionId, [$eventType]);
    }

    /**
     * Check if an active hook exists for any of the given events on a collection.
     *
     * @param  array<int, string>  $eventTypes
     */
    public function hasAnyHooks(int $appId, int $collectionId, array $eventTypes): bool
    {
        return CloudHook::query()
            ->where('app_id', $appId)
            ->where('collection_id', $collectionId)
            ->whereIn('event_type', $eventTypes)
            ->where('active', true)
            ->exists();
    }
}
