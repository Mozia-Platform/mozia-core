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
     * Register or update an installation, binding it to a caller-proven owner (Push-03).
     *
     * The owner (`$ownerAppUserId`) is supplied by the controller from the AUTHENTICATED principal
     * — never from request input — so a caller cannot bind a device to an arbitrary app user.
     * Keyed on (app_id, device_token): presenting the device token proves possession of that
     * device, so re-registering the same token under a new session legitimately reassigns the
     * device (the logout→login case). This is possession-based reassignment, not the silent,
     * id-based ownership transfer the previous `updateOrCreate` allowed. Device tokens are unique
     * per app, so this never reaches across apps.
     *
     * @param  array{device_token: string, device_type: string, app_version?: string, locale?: string, push_type?: string}  $data
     */
    public function register(App $app, array $data, ?int $ownerAppUserId, ?int $appSessionId = null): Installation
    {
        return Installation::query()->updateOrCreate(
            [
                'app_id' => $app->id,
                'device_token' => $data['device_token'],
            ],
            [
                'device_type' => $data['device_type'],
                'app_user_id' => $ownerAppUserId, // from the authenticated principal, not the body
                'app_session_id' => $appSessionId, // the session that registered it (for per-device logout)
                'app_version' => $data['app_version'] ?? null,
                'locale' => $data['locale'] ?? null,
                'push_type' => $data['push_type'] ?? null,
            ],
        );
    }

    /**
     * Detach the device(s) a single session registered (current-device logout / one session
     * revoked): clear the user and session links so that device stops receiving that user's
     * notifications, WITHOUT touching the user's other devices. The device row remains and may
     * re-register. Returns the number detached.
     */
    public function detachSessionDevices(int $appId, int $appSessionId): int
    {
        return Installation::query()
            ->where('app_id', $appId)
            ->where('app_session_id', $appSessionId)
            ->update(['app_user_id' => null, 'app_session_id' => null]);
    }

    /**
     * Whether the given app user owns this installation.
     */
    public function isOwnedByAppUser(Installation $installation, int $appUserId): bool
    {
        return (int) $installation->app_user_id === $appUserId;
    }

    /**
     * Detach every installation of an app user (logout / session revocation): the device rows
     * remain, but stop being associated with the user, so the user no longer receives their
     * notifications on that device. Returns the number detached.
     */
    public function detachAppUserDevices(App $app, int $appUserId): int
    {
        return Installation::query()
            ->where('app_id', $app->id)
            ->where('app_user_id', $appUserId)
            ->update(['app_user_id' => null, 'app_session_id' => null]);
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
