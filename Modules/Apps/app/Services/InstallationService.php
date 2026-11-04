<?php

namespace Modules\Apps\app\Services;

use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\Installation;

class InstallationService
{
    /**
     * List installations for an app.
     *
     * @return array{items: \Illuminate\Database\Eloquent\Collection, total: int}
     */
    public function listForApp(App $app, int $limit = 50, int $skip = 0): array
    {
        $query = Installation::query()
            ->where('app_id', $app->id)
            ->with('appUser:id,name,email');  // shaped per viewer in the Resource (AUTH-04)

        $total = $query->count();

        $items = (clone $query)
            ->latest()
            ->skip($skip)
            ->take($limit)
            ->get();

        return ['items' => $items, 'total' => $total];
    }

    /**
     * Register or update an installation.
     *
     * @param  array{device_token: string, device_type: string, app_user_id?: int, app_version?: string, locale?: string, push_type?: string}  $data
     */
    public function upsert(App $app, array $data): Installation
    {
        return Installation::query()->updateOrCreate(
            [
                'app_id' => $app->id,
                'device_token' => $data['device_token'],
            ],
            [
                'device_type' => $data['device_type'],
                'app_user_id' => $data['app_user_id'] ?? null,
                'app_version' => $data['app_version'] ?? null,
                'locale' => $data['locale'] ?? null,
                'push_type' => $data['push_type'] ?? null,
            ],
        );
    }

    /**
     * Remove an installation.
     */
    public function delete(Installation $installation): bool
    {
        return $installation->delete();
    }

    /**
     * Find an installation by ID for a given app.
     */
    public function findForApp(App $app, int $installationId): ?Installation
    {
        return Installation::query()
            ->where('app_id', $app->id)
            ->where('id', $installationId)
            ->first();
    }
}
