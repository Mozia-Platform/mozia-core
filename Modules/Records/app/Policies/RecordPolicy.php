<?php

namespace Modules\Records\app\Policies;

use App\Enums\Permission;
use App\Models\User;
use Modules\Apps\app\Models\App;
use Modules\Records\app\Models\Record;

class RecordPolicy
{
    /**
     * Determine if the user can browse the app's records.
     *
     * Every list surface authorized `view` on the App, which resolves to
     * `AppPolicy::view` -- bare membership -- so a role carrying no permissions browsed
     * every record through the Inertia page, `GET /records` and `/search` alike, while
     * `view()` below refused the same person on `show`. One capability, two answers.
     * All three list surfaces ask this instead.
     */
    public function viewAny(User $user, App $app): bool
    {
        return $app->userBelongsToApp($user)
            && $app->userHasPermission($user, Permission::RecordsRead);
    }

    /**
     * Determine if the user can view the record.
     */
    public function view(User $user, Record $record): bool
    {
        $app = $record->app;

        if (! $app->userBelongsToApp($user)) {
            return false;
        }

        if (! $app->userHasPermission($user, Permission::RecordsRead)) {
            return false;
        }

        return $record->canUserRead($user, $app);
    }

    /**
     * Determine if the user can create records in the app.
     */
    public function create(User $user, App $app): bool
    {
        return $app->userHasPermission($user, Permission::RecordsCreate);
    }

    /**
     * Determine if the user can update the record.
     */
    public function update(User $user, Record $record): bool
    {
        $app = $record->app;

        if (! $app->userBelongsToApp($user)) {
            return false;
        }

        if (! $app->userHasPermission($user, Permission::RecordsUpdate)) {
            return false;
        }

        return $record->canUserWrite($user, $app);
    }

    /**
     * Determine if the user can delete the record.
     */
    public function delete(User $user, Record $record): bool
    {
        $app = $record->app;

        if (! $app->userBelongsToApp($user)) {
            return false;
        }

        if (! $app->userHasPermission($user, Permission::RecordsDelete)) {
            return false;
        }

        return $record->canUserWrite($user, $app);
    }
}
