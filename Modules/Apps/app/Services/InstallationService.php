<?php

namespace Modules\Apps\app\Services;

use Illuminate\Database\QueryException;
use Modules\Apps\app\Exceptions\InstallationOwnershipConflictException;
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
     * Keyed on (app_id, device_token); device tokens are unique per app, so this never reaches
     * across apps.
     *
     * Ownership is NOT transferable by possession of a token. A push token proves possession of a
     * device, not ownership of another user's installation: if the token is already owned by a
     * DIFFERENT app user, registration throws {@see InstallationOwnershipConflictException} rather
     * than reassigning it. The only legitimate reassignments are therefore:
     *   - the token is unowned (a prior owner logged out, detaching it) → the caller claims it;
     *   - the token is already the caller's own → an idempotent refresh (new session link, metadata).
     * Account switching on a shared device works through proper logout (which detaches or deletes
     * the installation) FOLLOWED BY the new user's registration — never by one live user presenting
     * another live user's token.
     *
     * `$allowOwnerReassignment` is reserved for the privileged, capability-gated server/dashboard
     * path (`installations.write`), where a trusted operator may deliberately rebind a device; it
     * is false for every app-user-facing path (self-service and login/signup deviceInfo).
     *
     * Concurrency: the (app_id, device_token) unique index is the real arbiter. A race on a brand
     * new token lets exactly one insert win; the loser re-resolves and re-checks ownership, so a
     * concurrent registration can neither bypass the ownership guard nor duplicate the row.
     *
     * @param  array{device_token: string, device_type: string, app_version?: string, locale?: string, push_type?: string}  $data
     *
     * @throws InstallationOwnershipConflictException when the token is owned by a different app user and reassignment is not permitted
     */
    public function register(
        App $app,
        array $data,
        ?int $ownerAppUserId,
        ?int $appSessionId = null,
        bool $allowOwnerReassignment = false,
    ): Installation {
        $attributes = [
            'app_id' => $app->id,
            'device_token' => $data['device_token'],
        ];
        $values = [
            'device_type' => $data['device_type'],
            'app_user_id' => $ownerAppUserId, // from the authenticated principal, not the body
            'app_session_id' => $appSessionId, // the session that registered it (for per-device logout)
            'app_version' => $data['app_version'] ?? null,
            'locale' => $data['locale'] ?? null,
            'push_type' => $data['push_type'] ?? null,
        ];

        // Privileged server/dashboard path: an authorized operator may rebind a device explicitly.
        if ($allowOwnerReassignment) {
            return Installation::query()->updateOrCreate($attributes, $values);
        }

        $existing = Installation::query()->where($attributes)->first();
        $this->guardOwnership($existing, $ownerAppUserId);

        if ($existing !== null) {
            // Unowned (claimable) or already ours: update in place; never flips to a new owner.
            return tap($existing)->update($values);
        }

        // No row yet — create. A concurrent insert of the same token must not slip past the guard,
        // so on a unique-constraint race we re-resolve the winning row and re-check ownership.
        try {
            return Installation::query()->create($attributes + $values);
        } catch (QueryException $e) {
            if (! $this->isUniqueViolation($e)) {
                throw $e;
            }
            $winner = Installation::query()->where($attributes)->firstOrFail();
            $this->guardOwnership($winner, $ownerAppUserId);

            return tap($winner)->update($values);
        }
    }

    /**
     * Guard: a token owned by a DIFFERENT app user cannot be rebound to the caller. Unowned
     * (detached after logout) or self-owned tokens pass.
     *
     * @throws InstallationOwnershipConflictException
     */
    private function guardOwnership(?Installation $existing, ?int $ownerAppUserId): void
    {
        if ($existing !== null
            && $existing->app_user_id !== null
            && (int) $existing->app_user_id !== (int) $ownerAppUserId) {
            throw new InstallationOwnershipConflictException();
        }
    }

    /**
     * Whether a QueryException is a unique-constraint violation, portably across the supported
     * engines (SQLSTATE 23505 on PostgreSQL, 23000 on MySQL/MariaDB/SQLite).
     */
    private function isUniqueViolation(QueryException $e): bool
    {
        return in_array((string) $e->getCode(), ['23505', '23000'], true);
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
