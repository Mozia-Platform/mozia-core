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
     * The installation a given session currently owns ("this device"). Self-management operations
     * resolve the caller's own installation this way — bound to the authenticated session, never by
     * a client-supplied id or by a bare device token — so a caller can only act on its own device.
     */
    public function currentForSession(App $app, int $appSessionId): ?Installation
    {
        return Installation::query()
            ->where('app_id', $app->id)
            ->where('app_session_id', $appSessionId)
            ->first();
    }

    /**
     * Rotate the device token of the caller's own installation, in place. The token is NOT upserted
     * by value (that would let a known token be stolen): the row is the caller's session-bound
     * installation, and only its token changes. A collision with another device's token in the same
     * app surfaces as a conflict rather than reassigning that other device.
     *
     * @throws \Illuminate\Database\QueryException on a (app_id, device_token) unique collision
     */
    public function rotateToken(Installation $installation, string $newDeviceToken): Installation
    {
        $installation->update(['device_token' => $newDeviceToken]);

        return $installation;
    }

    /**
     * Update the permitted, non-identifying metadata of the caller's own installation. Ownership,
     * the session link and the device token are never changed here.
     *
     * @param  array{device_type?: string, app_version?: string|null, locale?: string|null, push_type?: string|null}  $data
     */
    public function updateMetadata(Installation $installation, array $data): Installation
    {
        $installation->fill(array_intersect_key($data, array_flip([
            'device_type', 'app_version', 'locale', 'push_type',
        ])))->save();

        return $installation;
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
